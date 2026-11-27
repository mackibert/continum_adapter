<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
//echo $_SERVER['HTTP_ORIGIN'];
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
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

$db = mysqli_connect("localhost", "admin", "1303mack", "DHSADAPTER_TEST");
//$db->set_charset('ISO-8859-1');
if (!$db) {
    exit("Verbindungsfehler: " . mysqli_connect_error());
}

$date = date_create();
date_timestamp_get($date);
$name = $_GET['name'];
$frb = $_GET['frb'];
$create = $_GET['create'];

echo "<table>";
echo "<tr>";
echo "<td valign='top' style='width: 30%;'>";

$sqlfrb = ("SELECT * FROM frbobject order by timestamp desc limit 80");
echo "<h2>Transaktionen</h2>";
foreach ($db->query($sqlfrb) as $rowFrb) {
    echo "* <a href='?frb=" . $rowFrb['transaction_id'] . "'>" . $rowFrb['transaction_id'] . " - " . $rowFrb['email'] . "</a><br/>";
}

echo "</td>";
echo "<td valign='top' style='width: 20%'>";
echo "<h2>Transaktion</h2>";
if (isset($name)) {
    $sql = ("SELECT * FROM frbobject where email = '" . $name . "'");
}
if (isset($frb)) {
    $sql = ("SELECT * FROM frbobject where transaction_id = '" . $frb . "'");
}

$veto = false;
$mitglied = false;
$mailAddresses = [];
$result = array();

foreach ($db->query($sql) as $row) {

    echo $row['timestamp'] . " " .  $row['source_name'] . "<br/>€ " . $row['amount']  . "<br/><small> " . $row['email'] . "</small>:<br/><br/>";
    
    echo var_dump($row);
    echo ("<hr/>");

    echo "</td>";
    echo "<td valign='top' style='width: 20%'>";
    echo "<h2>User</h2>";

    $sqlUser = ("SELECT * FROM user where email = '" . $row['email'] . "'");
    foreach ($db->query($sqlUser) as $rowUser) {
        echo $rowUser['firstname'] . " " .  $rowUser['lastname'] . "<br/><small> " . $rowUser['email'] . "</small><br/>";
    }

    echo "</td>";
    echo "<td valign='top' style='width: 20%'>";
    echo "<h2>Mails</h2>";

    $sqlMail = ("SELECT * FROM mailer where address = '" . $row['email'] . "' order by timestamp desc");
    foreach ($db->query($sqlMail) as $rowMail) {
        echo $rowMail['timestamp'] . " " .  $rowMail['subject'] . "<br/><small> " . $rowMail['address'] . "</small><br/>";
    }

    echo ("<hr/>");

    if (isset($create)) {

        $tempid = $row['id'] * 100 + 1;
        $token = dhsRequiredEnv('DHS_MIGRATED_EXPORT_NAV_D_TT_8976345_FRB_PHP_BEC239E2_TOKEN_1');
        $createSQL = ("insert into user (id, firstname, lastname, street, zipcode, city, email, access_token, onetimetoken, password, salutation, username, userid, status) values (" . $tempid . ",'" . $row['first_name'] . "', '" . $row['last_name'] . "', '" . $row['address'] . "', '" . $row['post_code'] . "', '" . $row['city'] . "',  '" . $row['email'] . "',  '" . $token . "',  '" . $token . "', '" . $token . "', '" . $row['salutation'] . "', '" . $row['email'] . "', '" . $row['email'] . "', 'Created by php helper for transaction " . $frb . "')");
        echo $createSQL;

        try {
            if ($db->query($createSQL) === true) {
                echo "User " . $row['email'] . " (" . $tempid . ") created<br/>";
            } else {
                echo "Error: " . $createSQL . "<br>" . $db->error;
            }
        } catch (mysqli_sql_exception $e) {

            echo ($e);
        }

    }

}

echo "</td>";
echo "</tr>";
echo "</table>";
