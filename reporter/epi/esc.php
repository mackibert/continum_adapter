<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$allowedOrigins = [
    'https://herzstiftung.de',
    'https://www.herzstiftung.de',
    'https://beauftragte-herzstiftung-dev.datafarm.de',
    'https://beauftragte-herzstiftung-stage.datafarm.de',
    'https://www.beauftragte-herzstiftung.de',
    'https://beauftragte-herzstiftung.de',
    'https://adapter.herzstiftung.de',
    'https://adapter-neu.herzstiftung.de',
    'https://adapter-alternate.herzstiftung.de',
    'https://stage.herzstiftung.de',
    'https://dev.herzstiftung.de',
    'http://localhost:3000',
    'http://localhost:8080',
    'http://localhost:4200',
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}

header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin');
header('Access-Control-Max-Age: 86400');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$adapterRoot = '/data/app/vhosts/adapter/';
$env = escLoadEnv($adapterRoot . '.env');
$dbAdapter = escConnectDatabase($env);

$rawInput = file_get_contents('php://input') ?: '';
$jsonInput = json_decode($rawInput, true);
$input = array_replace($_GET, $_POST, is_array($jsonInput) ? $jsonInput : []);
$email = preg_replace('/\s+/', '', trim((string)($input['ernie'] ?? $input['email'] ?? '')));
$salutation = trim((string)($input['ernie_sal'] ?? $input['salutation'] ?? ''));
$firstname = trim((string)($input['ernie_first'] ?? $input['firstname'] ?? $input['first_name'] ?? ''));
$lastname = trim((string)($input['ernie_last'] ?? $input['lastname'] ?? $input['last_name'] ?? ''));
$remove = (string)($input['bert'] ?? $input['remove'] ?? '0');
$company = strtoupper(trim((string)($input['show'] ?? $input['company'] ?? 'DHS')));
$action = strtolower(trim((string)($input['action'] ?? '')));

if ($action === 'status') {
    escHandleStatus($email, $company, $env, $dbAdapter);
}

if ($action === 'register') {
    $remove = '0';
}

if ($action === 'unsubscribe') {
    $remove = '1';
}

$status = [
    'broadmail' => false,
    'db_saved' => false,
    'errors' => [],
];

if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $status['errors'][] = 'Invalid or missing email';
}
if (!in_array($remove, ['0', '1'], true)) {
    $status['errors'][] = 'Invalid remove flag';
}
if (!in_array($company, ['DHS', 'KHS'], true)) {
    $status['errors'][] = 'Invalid newsletter list';
}

escWriteLogLine($adapterRoot . '_/logs/unsubscribe/unsubscriber.list', [
    time(),
    date('Y-m-d H:i:s'),
    $email,
    $remove === '1' ? 'unsubscribe' : 'subscribe',
    $company,
]);
escWriteLogLine(__DIR__ . '/esc-log.log', [
    date('c'),
    $remove === '1' ? '-' : '+',
    $email,
    $company,
]);

if (empty($status['errors'])) {
    $existingCount = $dbAdapter instanceof mysqli ? escCountNewsletterRows($dbAdapter, $email, $company) : 0;

    try {
        if ($remove === '1') {
            $message = escBroadmailRemove($email, $env);
            $status['broadmail'] = true;
            $status['db_saved'] = escStore($dbAdapter, $firstname, $lastname, $email, $existingCount + 1000, $company, 'REMOVED | ' . $message);
        } elseif ($existingCount === 0) {
            $message = $company === 'KHS'
                ? escBroadmailAdd($email, 358256932018, 361668147118, $salutation, $firstname, $lastname, $env)
                : escBroadmailAdd($email, 4055334043, 4055334042, $salutation, $firstname, $lastname, $env);
            $status['broadmail'] = true;
            $status['db_saved'] = escStore($dbAdapter, $firstname, $lastname, $email, $existingCount + 1, $company, 'ADDED | ' . $message);
        } else {
            $status['broadmail'] = true;
            $status['db_saved'] = escStore($dbAdapter, $firstname, $lastname, $email, $existingCount + 1, $company, 'ADDING declined, no further action');
        }
    } catch (Throwable $exception) {
        $status['errors'][] = $exception->getMessage();
        error_log('esc.php error: ' . $exception->getMessage());
    }
}

if ($dbAdapter instanceof mysqli) {
    $dbAdapter->close();
}

http_response_code(empty($status['errors']) ? 200 : 500);
echo json_encode([
    'ok' => empty($status['errors']),
    'operation' => $remove === '1' ? 'unsubscribe' : 'register',
    'status' => empty($status['errors']) ? 'ok' : 'error',
    'email' => $email,
    'company' => $company,
    'broadmail' => $status['broadmail'],
    'db_saved' => $status['db_saved'],
    'errors' => $status['errors'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
exit;

function escHandleStatus(string $email, string $company, array $env, ?mysqli $db): never
{
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        escJsonResponse(422, [
            'ok' => false,
            'operation' => 'status',
            'status' => 'invalid',
            'email' => $email,
            'error' => 'Invalid or missing email',
        ]);
    }

    if (!in_array($company, ['DHS', 'KHS'], true)) {
        escJsonResponse(422, [
            'ok' => false,
            'operation' => 'status',
            'status' => 'invalid',
            'email' => $email,
            'error' => 'Invalid newsletter list',
        ]);
    }

    try {
        $remote = escBroadmailStatus($email, $company, $env);
        if ($db instanceof mysqli) {
            $db->close();
        }

        escJsonResponse(200, [
            'ok' => true,
            'operation' => 'status',
            'email' => $email,
            'company' => $company,
            'status' => $remote['blacklisted']
                ? 'blacklisted'
                : ($remote['registered'] ? ($remote['valid'] ? 'subscribed' : 'pending') : 'not_subscribed'),
            'registered' => $remote['registered'],
            'valid' => $remote['valid'],
            'blacklisted' => $remote['blacklisted'],
        ]);
    } catch (Throwable $exception) {
        if ($db instanceof mysqli) {
            $db->close();
        }
        error_log('esc.php status error: ' . $exception->getMessage());
        escJsonResponse(502, [
            'ok' => false,
            'operation' => 'status',
            'status' => 'unavailable',
            'email' => $email,
            'error' => $exception->getMessage(),
        ]);
    }
}

function escJsonResponse(int $httpCode, array $payload): never
{
    http_response_code($httpCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function escLoadEnv(string $envFile): array
{
    if (!is_readable($envFile)) {
        return [];
    }

    $env = [];
    foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) {
            continue;
        }

        [$key, $value] = explode('=', $line, 2);
        $env[trim($key)] = trim($value, " \t\"'");
    }

    return $env;
}

function escEnvValue(array $env, string $key, ?string $fallback = null): ?string
{
    $value = $env[$key] ?? getenv($key);
    if ($value === false || $value === null || $value === '') {
        return $fallback;
    }

    return (string)$value;
}

function escConnectDatabase(array $env): ?mysqli
{
    $dbName = escEnvValue($env, 'DB_NAME_continum_stage', '');
    $dbUser = escEnvValue($env, 'DB_USER_continum_stage', '');

    if ($dbName === '' || $dbUser === '') {
        error_log('esc.php DB skipped: missing database configuration');
        return null;
    }

    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli(
        escEnvValue($env, 'DB_HOST_continum_stage', 'localhost'),
        $dbUser,
        escEnvValue($env, 'DB_PASS_continum_stage', ''),
        $dbName,
        (int)escEnvValue($env, 'DB_PORT_continum_stage', '3306')
    );

    if ($db->connect_error) {
        error_log('esc.php DB connect error: ' . $db->connect_error);
        return null;
    }

    $db->set_charset('utf8mb4');
    return $db;
}

function escWriteLogLine(string $filename, array $values): void
{
    $line = implode(';', array_map(static function ($value): string {
        return str_replace(["\r", "\n", ';'], [' ', ' ', ','], (string)$value);
    }, $values)) . PHP_EOL;

    if (@file_put_contents($filename, $line, FILE_APPEND | LOCK_EX) === false) {
        error_log('esc.php log write failed: ' . $filename);
    }
}

function escCountNewsletterRows(?mysqli $db, string $email, string $company): int
{
    if (!$db instanceof mysqli) {
        return 0;
    }

    $stmt = $db->prepare('SELECT COUNT(*) FROM newsletter WHERE email = ? AND company = ?');
    if (!$stmt) {
        error_log('esc.php DB prepare failed: ' . $db->error);
        return 0;
    }

    $stmt->bind_param('ss', $email, $company);
    $stmt->execute();
    $stmt->bind_result($count);
    $stmt->fetch();
    $stmt->close();

    return (int)$count;
}

function escStore(?mysqli $db, string $firstname, string $lastname, string $email, int $remove, string $company, string $message): bool
{
    if (!$db instanceof mysqli) {
        return false;
    }

    $stmt = $db->prepare('INSERT INTO newsletter (firstname, lastname, email, `remove`, company, message) VALUES (?, ?, ?, ?, ?, ?)');
    if (!$stmt) {
        error_log('esc.php DB prepare failed: ' . $db->error);
        return false;
    }

    $stmt->bind_param('sssiss', $firstname, $lastname, $email, $remove, $company, $message);
    $success = $stmt->execute();
    if (!$success) {
        error_log('esc.php DB insert failed: ' . $stmt->error);
    }
    $stmt->close();

    return $success;
}

function escBroadmailCredentials(array $env): array
{
    return [
        'mandator_id' => (int)escEnvValue($env, 'BROADMAIL_MANDATOR_ID', '4055334030'),
        'username' => escEnvValue($env, 'BROADMAIL_USERNAME', ''),
        'password' => escEnvValue($env, 'BROADMAIL_PASSWORD', ''),
    ];
}

function escBroadmailLogin(array $env): string
{
    $credentials = escBroadmailCredentials($env);
    if ($credentials['username'] === '' || $credentials['password'] === '') {
        throw new RuntimeException('Broadmail credentials missing');
    }

    $client = new SoapClient('https://api.campaign.episerver.net/soap11/RpcSession?wsdl');
    return (string)$client->login(new SoapVar($credentials['mandator_id'], XSD_LONG), $credentials['username'], $credentials['password']);
}

function escBroadmailLogout(string $sessionId): void
{
    if ($sessionId === '') {
        return;
    }

    try {
        $client = new SoapClient('https://api.campaign.episerver.net/soap11/RpcSession?wsdl');
        $client->logout($sessionId);
    } catch (Throwable $exception) {
        error_log('esc.php Broadmail logout failed: ' . $exception->getMessage());
    }
}

function escBroadmailAdd(string $email, int $recipientListId, int $optinProcessId, string $salutation, string $firstname, string $lastname, array $env): string
{
    $sessionId = escBroadmailLogin($env);
    try {
        $client = new SoapClient('https://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');
        $client->add2(
            $sessionId,
            $recipientListId,
            $optinProcessId,
            $email,
            $email,
            ['salutation', 'firstname', 'lastname'],
            [$salutation, $firstname, $lastname]
        );
        return 'Broadmail add sent';
    } finally {
        escBroadmailLogout($sessionId);
    }
}

function escBroadmailRemove(string $email, array $env): string
{
    $sessionId = escBroadmailLogin($env);
    try {
        $client = new SoapClient('https://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');
        $client->remove($sessionId, 4055334043, $email);
        return 'Broadmail remove sent';
    } finally {
        escBroadmailLogout($sessionId);
    }
}

function escBroadmailStatus(string $email, string $company, array $env): array
{
    $sessionId = escBroadmailLogin($env);
    $listId = $company === 'KHS'
        ? (int)escEnvValue($env, 'BROADMAIL_KHS_RECIPIENT_LIST_ID', '358256932018')
        : (int)escEnvValue($env, 'BROADMAIL_DHS_RECIPIENT_LIST_ID', '4055334043');

    try {
        $recipient = new SoapClient('https://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');
        $registered = (bool)$recipient->contains($sessionId, $listId, $email);
        $valid = $registered && (bool)$recipient->containsValid($sessionId, $listId, $email);

        $blacklist = new SoapClient('https://api.campaign.episerver.net/soap11/RpcBlacklist?wsdl');
        $blacklisted = (bool)$blacklist->isBlacklisted($sessionId, $email);

        return [
            'registered' => $registered,
            'valid' => $valid,
            'blacklisted' => $blacklisted,
        ];
    } finally {
        escBroadmailLogout($sessionId);
    }
}

if (false) {
// .env laden — nur DB-Properties
$escEnv = [];
foreach (file('/data/app/vhosts/adapter/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    $line = trim($line);
    if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
    [$k, $v] = explode('=', $line, 2);
    $key = trim($k);
    if (str_starts_with($key, 'DB_')) {
        $escEnv[$key] = trim($v, " \t\"'");
    }
}

$dbAdapter = new mysqli(
    $escEnv['DB_HOST_continum_stage'] ?? 'localhost',
    $escEnv['DB_USER_continum_stage'] ?? '',
    $escEnv['DB_PASS_continum_stage'] ?? '',
    $escEnv['DB_NAME_continum_stage'] ?? '',
    (int)($escEnv['DB_PORT_continum_stage'] ?? 3306)
);
if ($dbAdapter->connect_error) {
    error_log('esc.php DB connect error: ' . $dbAdapter->connect_error);
}
$dbAdapter->set_charset('utf8mb4');

$adapter_root = '/data/app/vhosts/adapter/';

require_once __DIR__ . '/nusoap/nusoap.php';
require_once __DIR__ . '/sanitize.php';


// Definiere erlaubte Origins für CORS-Sicherheit
$allowed_origins = [
    'https://herzstiftung.de',
    'https://www.herzstiftung.de',
    'https://beauftragte-herzstiftung-dev.datafarm.de',
    'https://beauftragte-herzstiftung-stage.datafarm.de',
    'https://www.beauftragte-herzstiftung.de',
    'https://beauftragte-herzstiftung.de',
    'https://adapter.herzstiftung.de',
    'https://adapter-neu.herzstiftung.de',
    'https://adapter-alternate.herzstiftung.de',
    'https://stage.herzstiftung.de',
    'https://dev.herzstiftung.de',
    'http://localhost:3000',
    'http://localhost:8080',
    'http://localhost:4200'
];


// https://beauftragte-herzstiftung-stage.datafarm.de
// CORS Headers setzen
if (isset($_SERVER['HTTP_ORIGIN'])) {
    $origin = $_SERVER['HTTP_ORIGIN'];
    
    // Debug: Log alle Origins für Debugging
    error_log("CORS DEBUG: Received Origin: " . $origin);
    error_log("CORS DEBUG: Allowed Origins: " . implode(', ', $allowed_origins));
    
    // Prüfe ob Origin in der Whitelist ist
    if (in_array($origin, $allowed_origins)) {
        header("Access-Control-Allow-Origin: $origin");
        error_log("CORS DEBUG: Origin erlaubt, Header gesetzt");
    } else {
        // Log unerlaubte Origins für Debugging
        error_log("CORS: Unerlaubter Origin: " . $origin);
        // Fallback auf ersten erlaubten Origin
        header("Access-Control-Allow-Origin: " . $allowed_origins[0]);
        error_log("CORS DEBUG: Fallback Header gesetzt zu: " . $allowed_origins[0]);
    }
    
    header('Access-Control-Allow-Credentials: true');
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin");
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
    
    // Debug Header für Entwicklung
    header("X-CORS-Debug: CORS headers set for origin: $origin");
} else {
    // Debug: Kein Origin Header empfangen
    error_log("** CORS DEBUG: Kein HTTP_ORIGIN Header empfangen!");
    // Setze dennoch CORS-Headers für alle Fälle
    header("Access-Control-Allow-Origin: " . $allowed_origins[4]);
    header("X-CORS-Debug: No origin header, fallback set");
}

// Handle preflight OPTIONS requests
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    error_log("CORS DEBUG: OPTIONS Preflight Request empfangen");
    
    // Setze die gleichen Headers für preflight
    if (isset($_SERVER['HTTP_ORIGIN'])) {
        $origin = $_SERVER['HTTP_ORIGIN'];
        error_log("CORS DEBUG: OPTIONS Origin: " . $origin);
        
        if (in_array($origin, $allowed_origins)) {
            header("Access-Control-Allow-Origin: $origin");
            error_log("CORS DEBUG: OPTIONS Origin erlaubt");
        } else {
            header("Access-Control-Allow-Origin: " . $allowed_origins[0]);
            error_log("CORS DEBUG: OPTIONS Fallback gesetzt");
        }
    } else {
        header("Access-Control-Allow-Origin: " . $allowed_origins[0]);
        error_log("CORS DEBUG: OPTIONS kein Origin, Fallback gesetzt");
    }
    
    header('Access-Control-Allow-Credentials: true');
    header("Access-Control-Allow-Methods: GET, POST, OPTIONS, PUT, DELETE");
    header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin");
    header('Access-Control-Max-Age: 86400');
    header("X-CORS-Debug: OPTIONS preflight handled");
    
    // Erfolgreiche preflight response
    http_response_code(200);
    error_log("CORS DEBUG: OPTIONS Request beendet mit 200");
    exit(0); // SUCCESS exit code
}
$attributeNames = array('salutation', 'firstname', 'lastname');

// phpinfo();
$myfile = fopen($adapter_root . "_/logs/unsubscribe/unsubscriber.list", "a") or die("Unable to write unsubscriber.list file!");
fwrite($myfile, time() . ";" . date("Y-m-d H:i:s") . ";" . var_dump($_GET) . ";confirmed\n");
fclose($myfile);

// Document the request
$fields = [
    'ernie' => 'email',
    'ernie_sal' => 'string',
    'ernie_first' => 'string',
    'ernie_last' => 'string',
    'bert' => 'int',
    'show' => 'string'
];



if (1 == 2) {

    $sql_admin = ("select distinct(email), company, firstname, lastname from newsletter where timestamp>'2022-10-31';");
    $result = mysqli_query($dbAdapter, $sql_admin);
    foreach ($result as $row) {
       
        $attributeValues = array('',$row['firstname'], $row['lastname']);

        if ($row['company'] == "DHS") {
            ////echo "for DHS<br/>";
            easyAddToBroadmail($row['email'], $attributeNames, $attributeValues, '');
        } else {
            ////echo "for KHS<br/>";
            
            easyAddToBroadmailKHS($row['email'], $attributeNames, $attributeValues, '');
        }
    }
    mysqli_close($db);

} else {
    
    $message = "TS: " . time() . " ";
    
    $fields = [
        'ernie' => 'email',
        'ernie_sal' => 'string',
        'ernie_first' => 'string',
        'ernie_last' => 'string',
        'bert' => 'int',
        'show' => 'string'
    ];
    
    $data = sanitize($_GET, $fields);
    
    if (isset($data["ernie"])) {
        $email = str_replace(" ", "", $data["ernie"]);
        $salutation = str_replace(" ", "", $data["ernie_sal"]);
        $firstname = str_replace(" ", "", $data["ernie_first"]);
        $lastname = str_replace(" ", "", $data["ernie_last"]);
        $remove = str_replace(" ", "", $data["bert"]);
        $company = str_replace(" ", "", $data["show"]);
        
   
        
    } else {
        /*
        $email = "r-bausch@t-online.de";
        $salutation = "Herr";
        $firstname = "Rainer";
        $lastname = "Bausch";
        $remove = "0";
        $company = "DHS";
 */
        $email = time() . "@objectix.de";
        $salutation = "Herr";
        $firstname = "Markus";
        $lastname = "Schramm";
        $remove = "0";
        $company = "DHS";
        
    }
    $attributeValues = array($salutation, $firstname, $lastname);
    
    $myfile = fopen("esc-log.log", "a") or die("Unable to open file!");
    if ($remove=="0") {
        $txt = "+" . $email . " " . $remove . " " . $company . "\n";
    } else {
        $txt = "-" . $email . " " . $remove . " " . $company . "\n";
    }
    fwrite($myfile, $txt);
    fclose($myfile);

    
    $sql_admin = ("select email from newsletter where email='" . $email . "' and company = '" . $company . "';");
    ////echo $sql_admin;
    $result = mysqli_query($dbAdapter, $sql_admin);
    $row_cnt = $result->num_rows;
    //echo "Count : " . $row_cnt . "\n";
    
    /////
    // Löschen
    
    if ($remove==1) {
       //if ($row_cnt<3) {
           //echo "remove";
           store($firstname, $lastname, $email, ($row_cnt + 1000), $company, "REMOVED");
           $message .= (easyRemoveFromBroadmail($email, [], []));
       /*} else {
           //echo "RR" . $row_cnt;
           store($firstname, $lastname, $email, ($row_cnt + 1000), $company, "REMOVING declined, no further action");
       }*/
        //Redirect('https://www.herzstiftung.de/newsletter-abbestellen', false);
        $myfile = fopen($adapter_root . "_/logs/unsubscribe/unsubscriber.list", "a") or die("Unable to write unsubscriber.list file!");
        fwrite($myfile, time() . ";" . date("Y-m-d H:i:s") . ";" . $email . ";confirmed\n");
        fclose($myfile);
    }
    
    /////
    // Hinzufügen
    
    if ($remove==0) {
        
        $myfile = fopen($adapter_root . "_/logs/unsubscribe/unsubscriber.list", "a") or die("Unable to write unsubscriber.list file!");
        fwrite($myfile, time() . ";" . date("Y-m-d H:i:s") . ";" . $email . ";confirmed\n");
        fclose($myfile);
        
       if ($row_cnt==0) {
           //echo "a";
           if (isset($company) && $company == "DHS") {
               //echo "ad";
               $message .= "for DHS<br/>";
               $message .= easyAddToBroadmail($email, $attributeNames, $attributeValues, $message);
           }

           if (isset($company) && $company == "KHS") {
               //echo "dk";
               $message .= "for KHS<br/>";
               $message .= easyAddToBroadmailKHS($email, $attributeNames, $attributeValues, $message);
           }
           store($firstname, $lastname, $email, ($row_cnt + 1), $company, "ADDED");
          
       } else {
           //echo "RA";
           store($firstname, $lastname, $email, ($row_cnt + 1), $company, "ADDING declined, no further action");
       }
        //Redirect('https://www.herzstiftung.de/newsletter-abbestellen', false);
    }
   
    
}



function store($firstname, $lastname, $email, $remove, $company, $message)
{
    ////echo $firstname . " " . $lastname . " " . $email . " " . $remove . " " . $company . " " . $message;
    
    global $dbAdapter;
    $sql_admin = ("insert into newsletter (firstname, lastname, email, remove, company, message) values ('" . $firstname . "', '" . $lastname . "', '" . $email . "', '" . $remove . "', '" . $company . "', '" . $message . "')");
    ////echo $sql_admin;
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
    $recipientListId = new SoapVar(XSD_LONG, array('encoding'=>'UTF-8'), '4055334043');
    $broadmail_result = broadmail_removeFromBroadmail($sessionId, $recipientListId, $email, $attributeNames, $attributeValues);

    broadmail_logout($sessionId);

    return $broadmail_result;
}

function broadmail_login()
{
    //$client = new nusoap_client('https://api.broadmail.de/soap11/RpcSession?wsdl'); //
    $client = new SoapClient('https://api.campaign.episerver.net/soap11/RpcSession?wsdl');

    $mandatorId = 4055334030;
    $mandatorId = new SoapVar('4055334030', XSD_LONG); //, array('encoding' => 'UTF-8'));

    $username = getenv('BROADMAIL_USERNAME') ?: '';
    $password = getenv('BROADMAIL_PASSWORD') ?: '';
    
    //$session = $client->_call('login',array($mandatorId, $mandatorId, $mandatorId));
    //echo "Trying to login\n";
    //var_dump($client);

    $session = $client->login($mandatorId, $username, $password);
    //$session = $client->call('login', array($mandatorId, $username, $password));

    //echo "Login tried\n";
    //var_dump($session);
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
$param = array('mandatorId' => $mand, 'userID' => getenv('BROADMAIL_USERNAME') ?: '', 'password' => getenv('BROADMAIL_PASSWORD') ?: '');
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

    $param = array('sessionId' => $sessionId, 'recipientListId' => $recipientListId, 'optinProcessId' => $optinProcessId, 'recipientId' => $email, 'address' => $email, 'attributeNames' => $attributeNames, 'attributeValues' => $attributeValues);
    $client = new SoapClient('http://api.campaign.episerver.net/soap11/RpcRecipient?wsdl');
    $message .= $client->add2($sessionId, $recipientListId, $optinProcessId, $email, $email, $attributeNames, $attributeValues);
    //$message .= $client->call('add2', $param);

    $message .= "broadmail_call sent<br/>";

    //echo $message;

}

function redirect($url, $statusCode = 303)
{
    $url = str_replace("\n", "", $url);
   header('Location: ' . $url, true, $statusCode);
   die();
}
}
