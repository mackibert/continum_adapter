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
error_reporting(0);
require_once('./nusoap/nusoap.php');

/*
if (!isset($_GET['mitgliedsnummer'])) {
    echo "missing ref";
    return;
} 
*/


$wsdl = 'https://213.61.235.85:7187/DynamicsNAV100_TST_WS_NUP01/WS/Page/WS_ContactList?WSDL';

$username ="WEBEXT";
$password = dhsRequiredEnv('DHS_MIGRATED_EXPORT_NAV_NAV_SOAP_PHP_D94DC074_PASSWORD_1');

$auth = base64_encode($username . ":" . $password);
$authcontext = stream_context_create([
    "http" => [
        "header" => "Authorization: Basic $auth"
    ]
]);


$context = stream_context_set_default(array(
    'ssl'                => array(
        'peer_name'          => 'generic-server',
        'verify_peer'        => FALSE,
        'verify_peer_name'   => FALSE,
        'allow_self_signed'  => TRUE
    ),
    "http" => [
        "header" => "Authorization: Basic $auth"
    ]
    ));


$context = stream_context_create([
    'ssl' => [
        // set some SSL/TLS specific options
        'verify_peer' => false,
        'verify_peer_name' => false,
        'allow_self_signed' => true
    ],
    "http" => [
        "header" => "Authorization: Basic $auth"
    ]
]);

$client  = new soapclient($wsdl, [
    'location' => $wsdl,
    'trace' => true,
    'uri' => 'urn:microsoft-dynamics-schemas/page/ws_contactlist', 
    'stream_context' => $context
]);


//$result = $client->Read(array("No" => 7822430)); //$_GET['mitgliedsnummer']));
$result = $client->Read(array("No" => intval($_GET['name'])));

$myObj->id = $result->WS_ContactList->No;
$myObj->firstname = $result->WS_ContactList->First_Name;
$myObj->lastname = $result->WS_ContactList->Surname;
$myObj->name = $result->WS_ContactList->Name;
$myObj->address = $result->WS_ContactList->Address_2;
$myObj->zipcode = $result->WS_ContactList->Post_Code;
$myObj->city = $result->WS_ContactList->City;
$myObj->email = $result->WS_ContactList->E_Mail;
$myObj->phone = $result->WS_ContactList->Phone_No;
$myObj->title = $result->WS_ContactList->Job_Title;
$myObj->salutation = $result->WS_ContactList->Salutation_Code;
$myObj->status = $result->WS_ContactList->Address_Status_Code;

header('Content-Type: application/json');
echo json_encode($myObj);

exit();
