<?php
require_once dirname(__DIR__, 1) . '/config/bootstrap.php';
include '/home/adapter/crons/connect.php';
require_once '/home/adapter/epi/nusoap/nusoap.php';

$attributeNames = array('salutation', 'firstname', 'lastname');

if (1 == 2) {

    $sql_admin = ("select distinct(email), company, firstname, lastname from newsletter where timestamp>'2022-10-31';");
    $result = mysqli_query($dbAdapter, $sql_admin);
    foreach ($result as $row) {

       
        $attributeValues = array('',$row['firstname'], $row['lastname']);

        if ($row['company'] == "DHS") {
            echo "for DHS<br/>";
            easyAddToBroadmail($row['email'], $attributeNames, $attributeValues, '');
        } else {
            echo "for KHS<br/>";
            
            easyAddToBroadmailKHS($row['email'], $attributeNames, $attributeValues, '');
        }
    }
    mysqli_close($db);

} else {
    
    $message = "TS: " . time() . " ";

    if (isset($_GET["ernie"])) {
        $email = $_GET["ernie"];
        $salutation = $_GET["ernie_sal"];
        $firstname = $_GET["ernie_first"];
        $lastname = $_GET["ernie_last"];
        $remove = $_GET["bert"];
        $company = $_GET["show"];
    } else {
        $email = "schramm20230626_1@objectix.de";
        $salutation = "Herr";
        $firstname = "Markus";
        $lastname = "Schramm";
        $remove = "0";
        $company = "DHS";
    }
    
    $sanitized_input = filter_input(INPUT_GET, 'email', FILTER_SANITIZE_STRING);
    
    $sql_admin = ("select email from newsletter where email='" . $sanitized_input . "';");
    $result = mysqli_query($dbAdapter, $sql_admin);
    $row_cnt = $result->num_rows;
    echo "Count : " . $row_cnt;
    
    if ($row_cnt>0) {
        echo "Reject";
        store($firstname, $lastname, $email, $remove, $company, "STILL added, no further action");
        
    } else {
        echo "Continue";
        $attributeValues = array($salutation, $firstname, $lastname);

        $message .= $email . "-" . $company . "-" . $remove . "<br/>";

        if (isset($remove) && $remove == "1") {
            echo $email . " will be remove<br/>";
            var_dump(easyRemoveFromBroadmail($email, [], []));
        } else {
            $message .= $email . " will be added ";
            if (isset($company) && $company == "DHS") {
                $message .= "for DHS<br/>";
                $message .= easyAddToBroadmail($email, $attributeNames, $attributeValues, $message);
            }

            if (isset($company) && $company == "KHS") {
                $message .= "for KHS<br/>";
                $message .= easyAddToBroadmailKHS($email, $attributeNames, $attributeValues, $message);
            }
        }

        store($firstname, $lastname, $email, $remove, $company, $message);
    }
}

function store($firstname, $lastname, $email, $remove, $company, $message)
{
    echo $firstname . " " . $lastname . " " . $email . " " . $remove . " " . $company . " " . $message;
    
    global $dbAdapter;
    $sql_admin = ("insert into newsletter (firstname, lastname, email, remove, company, message) values ('" . $firstname . "', '" . $lastname . "', '" . $email . "', '" . $remove . "', '" . $company . "', '" . $message . "')");
    echo $sql_admin;
    mysqli_query($dbAdapter, $sql_admin);
}

function easyAddToBroadmail($email, $attributeNames, $attributeValues, $message)
{
    $message .= "easyAddToBroadmail<br/>";
    $sessionId = broadmail_login();
    $recipientListId = 4055334043;
    $optinProcessId = 4055334042;
    $message .= broadmail_add2broadmail($sessionId, $recipientListId, $optinProcessId, $email, $attributeNames, $attributeValues, $message);

    broadmail_logout($sessionId);

    return $message;
}

function easyAddToBroadmailKHS($email, $attributeNames, $attributeValues, $message)
{
    $sessionId = broadmail_login();
    $recipientListId = 358256932018;
    $optinProcessId = 361668147118;
    $message .= broadmail_add2broadmail($sessionId, $recipientListId, $optinProcessId, $email, $attributeNames, $attributeValues, $message);

    broadmail_logout($sessionId);

    return $message;
}

function easyRemoveFromBroadmail($email, $attributeNames, $attributeValues)
{
    $sessionId = broadmail_login();
    $recipientListId = 'xsd.long.4055334043';
    $broadmail_result = broadmail_removeFromBroadmail($sessionId, $recipientListId, $email, $attributeNames, $attributeValues);

    broadmail_logout($sessionId);

    return $broadmail_result;
}

function broadmail_login()
{
    //$client = new nusoap_client('https://api.broadmail.de/soap11/RpcSession?wsdl'); //
    $client = new SoapClient('https://api.campaign.episerver.net/soap11/RpcSession?wsdl');

    $mandatorId = 4055334030;
    $username = 'online@dhs-frankfurt.de';
    $password = dhsRequiredEnv('DHS_MIGRATED_EPI_ESC_PHP_348E9874_PASSWORD_1');
    
    //$session = $client->_call('login',array($mandatorId, $mandatorId, $mandatorId));

    $session = $client->login($mandatorId, $username, $password);
    return $session;

    /*$operation = $webservice->add2($session, $recipientListId, $optinProcessId, $recipientId, $emailAddress, $attributeNames, $attributeValues);
$message .=  "broadmail_login3<br/>";
$session = $client->logout($session);
$message .=  "broadmail_login4<br/>";
$message .=  '<pre>';
var_dump($operation);
$message .=  '</pre>';

$message .=  "broadmail_login<br/>";
$err = $client->getError();
if ($err) {
$message .=  '<h2>Constructor error</h2><pre>' . $err . '</pre>';
}

$mand = (int)4055334030;
$mand = new SoapVar(XSD_LONG, '4055334030');
// bm73eh61
$param = array('mandatorId' => $mand, 'userID' => 'online@dhs-frankfurt.de', 'password' => 'Haschen#NsF');
$message .=  var_dump($param) . "<br/>";
$result = $client->call('login', $param);

// Check for a fault
if ($client->fault) {
$message .=  "login-client fault<br/>";
$message .=  '<h2>Fault</h2><pre>';
print_r($result);
$message .=  '</pre>';
} else {
// Check for errors
$err = $client->getError();
if ($err) {
// Display the error
$message .=  '<h2>Error</h2><pre>' . $err . '</pre>';
} else {
// Display the result
//print_r("SESSION_ID from optivo <b>" . $result . "</b>");
$message .=  "SESSION_ID from optivo <b>" . $result . "</b><br/>";
return $result;
}
}
 */
}

function broadmail_logout($sessionId)
{

    /* $param = array('sessionId' => $sessionId);
return broadmail_call("logout", $param); */
}

function broadmail_add2broadmail($sessionId, $recipientListId, $optinProcessId, $email, $attributeNames, $attributeValues, $message)
{

    $message .= "broadmail_add2broadmail<br/>";
    $message .= $sessionId . "<br/>";
    $message .= $recipientListId . "<br/>";
    $message .= $recipientListId . "<br/>";
    $message .= $optinProcessId . "<br/>";
    $message .= $email . "<br/>";
    $message .= var_dump($attributeNames) . "<br/>";
    $message .= var_dump($attributeValues) . "<br/>";

    $message .= "broadmail_call prepare<br/>";

    //$param = array('sessionId' => $sessionId, 'recipientListId' => $recipientListId, 'optinProcessId' => $optinProcessId, 'recipientId' => $email, 'address' => $email, 'attributeNames' => $attributeNames, 'attributeValues' => $attributeValues);
    $client = new SoapClient('http://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');
    $message .= $client->add2($sessionId, $recipientListId, $optinProcessId, $email, $email, $attributeNames, $attributeValues);

    $message .= "broadmail_call sent<br/>";

    return $message;

}

/*
function broadmail_removeFromBroadmail($sessionId, $recipientListId, $email, $attributeNames, $attributeValues)
{
global $message;
$param = array('sessionId' => $sessionId, 'recipientListId' => $recipientListId, 'recipientId' => $email);
return broadmail_call_to_unsubscribe('add', $param);
}

function broadmail_getCount($sessionId, $recipientListId, $recipientFilterId)
{
$param = array('sessionId' => $sessionId, 'recipientListId' => $recipientListId, 'recipientFilterId' => $recipientFilterId);
return broadmail_call('getCount', $param);
}

function broadmail_createTemporary($sessionId, $negateCondition, $attributeName, $operation, $operationParameters)
{

$client = new __construct('https://api.broadmail.de/soap11/RpcRecipientFilt

er?wsdl');

$param = array('sessionId' => $sessionId, 'negateCondition' => $negateCondition, 'attributeName' => $attributeName, 'operation' => $operation, 'operationParameters' => $operationParameters);
$result = $client->call('createTemporary', $param);

return $result;
}

function broadmail_getRLName($sessionId, $recipientListId)
{
$param = array('sessionId' => $sessionId, 'recipientListId' => $recipientListId);
return broadmail_call('getCount', $param);
}

function broadmail_containsValid($sessionId, $empfaengerliste, $mail)
{

$param = array('sessionId' => $sessionId, 'empfaengerliste' => $empfaengerliste, 'mail' => $mail);
return broadmail_call('containsValid', $param);

}

function broadmail_getAttributes($sessionId, $empfaengerliste, $mail, $attributeNames)
{

$param = array('sessionId' => $sessionId, 'empfaengerliste' => $empfaengerliste, 'mail' => $mail, 'attributeNames' => $attributeNames);
return broadmail_call('getAttributes', $param);
}

function broadmail_call($call, $param)
{

$message .=  "broadmail_call<br/>";
$message .=  $call . "<br/>";
$message .=  var_dump($param) . "<br/>";

//$client = new nusoap_client('https://api.broadmail.de/soap11/RpcRecipient?wsdl');
$client = new SoapClient('http://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');

$result = $client->call($call, $param);
$message .=  "broadmail_call sent<br/>";

$message .=  $result;

return $result;
}

function broadmail_call_to_unsubscribe($call, $param)
{

$client = new __construct('https://api.broadmail.de/soap11/RpcUnsubscribe?wsdl');

$result = $client->call($call, $param);

return $result;
}
 */

/*function broadmail_add2broadmail($sessionId, $recipientListId, $optinProcessId, $email, $attributeNames, $attributeValues)
{
$message .=  "broadmail_add2broadmail<br/>";
$message .=  $sessionId . "<br/>";
$message .=  $recipientListId . "<br/>";
$message .=  $recipientListId . "<br/>";
$message .=  $optinProcessId . "<br/>";
$message .=  $email . "<br/>";
$message .=  var_dump($attributeNames) . "<br/>";
$message .=  var_dump($attributeValues) . "<br/>";

$param = array('sessionId' => $sessionId, 'recipientListId' => $recipientListId, 'optinProcessId' => $optinProcessId, 'recipientId' => $email, 'address' => $email, 'attributeNames' => $attributeNames, 'attributeValues' => $attributeValues);

$client = new SoapClient('http://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');
$result = $client->add2($session, $param);
$message .=  "broadmail_call sent<br/>";

//return broadmail_call('add2', $param);

}*/
