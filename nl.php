<?php
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

include '/data/app/paths.php';
include '/data/app/vhosts/adapter/_/helper/connect_ohne_nav.php';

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


//https://news.herzstiftung.de/gu/15/5EA6ZEZL-5EA6ZEZK-5DIBO4O8-OIKH6.php?https://news.herzstiftung.de/gu/15/5EA6ZEZL-5EA6ZEZK-1V2FVRM-159211T-U.html
// https://news.herzstiftung.de/gu/4/5ECQTYVR-5ECQTYVQ-5ECQTYVO-WM571Z.php?link=https%3A%2F%2Fnews.herzstiftung.de%2Fgu%2F4%2F5ECQTYVR-5ECQTYVQ-1V2FVRM-KY3Z67-U.html

//https://adapter.herzstiftung.de/nl.php?https://news.herzstiftung.de/gu/15/5EA6ZEZL-5EA6ZEZK-1V2FVRM-159211T-U.html
//echo var_dump($_GET)
$get = var_export($_GET, true);
$email = "1";
$only_email = false;

if (isset($_GET['link'])) {
    $link = $_GET['link'];
    $email = $_GET['email'];
    
    $merken = str_replace("(", "", $link);
    $merken = str_replace(")", "", $merken);
    $merken = str_replace("\"", "", $merken);

    $id = str_replace("array", "", $merken);
    $id = str_replace("//", "", $id);
    $id = str_replace("https:", "", $id);
    $id = str_replace("news.herzstiftung.de", "", $id);
    $id = str_replace(".html", "", $id);
    $id = str_replace("'", "", $id);
    $id = str_replace("_", ".", $id);
    $id = str_replace("=>", "", $id);
    $id = str_replace(" ", "", $id);
    $id = str_replace(",", "", $id);
    $id = trim($id);
    
    $fileid = str_replace("/", "_", $id);
    
    
    $myfile = fopen("./reporting/z_epi_unsubscribe.txt", "a") or die("Unable to open file z_epi_unsubscribe.txt!");
    fwrite($myfile, $get . "\n");
    fwrite($myfile, $email . " " . $id . "\n");
    fclose($myfile);
    
    $myfile = fopen("./unsubscribe/" . $fileid . ".del", "w") or die("Unable to write del file!");
    fwrite($myfile, $email);
    fclose($myfile);
    
    $myfile = fopen("./unsubscribe/unsubscriber.list", "a") or die("Unable to write unsubscriber.list file!");
    fwrite($myfile, time() . ";" . date("Y-m-d H:i:s") . ";" . $email . ";requested\n");
    fclose($myfile);

    // In DB ablegen
    global $dbAdapter;
    $sql_admin = ("insert into newsletter (firstname, lastname, email, remove, company, message) values ('-', '-', '" . $email . "', 'cancel', '-', '" . $link . "')");
    mysqli_query($dbAdapter, $sql_admin);

    
    Redirect('https://www.herzstiftung.de/newsletter-abbestellen?id=' . $link, false);
    
    /*
    $ch = curl_init("https://adapter.herzstiftung.de/epi/esc.php?ernie=" . $email . "&bert=1");

    //curl_setopt($ch, CURLOPT_FILE, $fp);
    curl_setopt($ch, CURLOPT_HEADER, 0);

    curl_exec($ch);
    if(curl_error($ch)) {
        fwrite($fp, curl_error($ch));
    }
    curl_close($ch);
    */
    
    //Redirect("https://adapter.herzstiftung.de/epi/esc.php?ernie=" . $email . "&bert=0", false);
    
} else {
    
    $only_email = true;
    $id = "only_email";
    
    $email = $_GET['email'];
    
    $myfile = fopen("./reporting/z_epi_unsubscribe.txt", "a") or die("Unable to open file z_epi_unsubscribe.txt 2!");
    fwrite($myfile, $get . "\n");
    fwrite($myfile, $email . " " . $id . "\n");
    fclose($myfile);
    
    //Redirect('https://www.herzstiftung.de/newsletter-abbestellen', false);
}

http_response_code(200);

/*
if (isset($_GET['link'])) {
    $get = $_GET['link'];
}

if (isset($_GET['id'])) {
    $get = $_GET['id'];
}

if (is_array($get)) {
    echo $get;
    
    $get = $get[0];
    echo $get[0];

    $parts = split($get, "&");
    //$email = $get[1];
    echo $parts[0];
    
}
*/


//echo $id;




function redirect($url, $statusCode = 303)
{
    $url = str_replace("\n", "", $url);
   header('Location: ' . $url, true, $statusCode);
   die();
}
