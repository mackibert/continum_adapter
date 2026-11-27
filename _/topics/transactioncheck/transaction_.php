<?php
require_once dirname(__DIR__, 3) . '/config/bootstrap.php';
if (isset($_SERVER['HTTP_ORIGIN'])) {
    header("Access-Control-Allow-Origin: {$_SERVER['HTTP_ORIGIN']}");
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Max-Age: 86400'); // cache for 1 day
}

// Access-Control headers are received during OPTIONS requests
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] == 'OPTIONS') {

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'])) {
        // may also be using PUT, PATCH, HEAD etc
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
    }

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header("Access-Control-Allow-Headers: {$_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']}");
    }
}
if (isset($_GET['transaction_id'])) {
    $tid = $_GET['transaction_id'];
}
if (empty($tid)) {
    die("Transaktions-ID fehlt.");
    //$tid = "FB-T-33778535";
}

// --- Verbindung zur Datenbank ---
//"app01-live", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%", "DHSADAPTER_STAGE"
$pdo = new PDO("mysql:host=app01-live;dbname=DHSADAPTER_STAGE;charset=utf8mb4", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// --- API-Konfiguration ---
$url  = "https://api.fundraisingbox.com/v1/transactions.json?criteria[token]=" . $tid;
$auth = dhsRequiredEnv('DHS_MIGRATED_TOPICS_TRANSACTIONCHECK_TRANSACTION_PHP_16A840F2_AUTH_1'); // Base64-codierter API-Key

// --- API-Aufruf ---
$ch = curl_init();
curl_setopt($ch, CURLOPT_URL, $url);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_setopt($ch, CURLOPT_HTTPHEADER, [
    "Accept: application/json",
    "Authorization: Basic $auth",
]);

$response = curl_exec($ch);
$httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

echo "HTTP-Code: $httpcode\n";
var_dump($response);

if ($response === false) {
    die("cURL-Fehler: " . curl_error($ch));
}

//echo "HTTP-Code: $httpcode\n";

$data = json_decode($response, true);
if (! isset($data['data'])) {
    die("Keine Transaktionen gefunden oder ungültige Antwort.\n");
}
echo var_dump($data);
$user = $data['data'][0];
//echo var_dump($user);
// --- SQL-Vorbereitung ---
$query = "
    INSERT INTO user (
        id, email, firstname, lastname, city, zipcode, country, street, name, status, source, salutation,birthdate,title,history, userid, username, password, onetimetoken, access_token
    ) VALUES (
        :id, :email, :firstname, :lastname,  :city, :zipcode, :country, :street, :name, :status, :source, :salutation, :birthdate, :title, :history, :userid, :username, :password, :onetimetoken, :access_token
    )
    ON DUPLICATE KEY UPDATE
        id = VALUES(id),
        email = VALUES(email),
        firstname = VALUES(firstname),
        lastname = VALUES(lastname),
        city = VALUES(city),
        zipcode = VALUES(zipcode),
        country = VALUES(country),
        street = VALUES(street),
        name = VALUES(name),
        status = VALUES(status),
        source = VALUES(source),
        salutation = VALUES(salutation),
        birthdate = VALUES(birthdate),
        title = VALUES(title),
        history = VALUES(history),
        userid = VALUES(userid), 
        username = VALUES(username),
        password = VALUES(password),
        onetimetoken = VALUES(onetimetoken),
        access_token = VALUES(access_token)
";

$birthdate = !empty($user['birthday']) ? date('Y-m-d H:i:s', strtotime($user['birthday'])) : null;
$salutation = ($user['salutation'] == 'Mr.' ? 'Herr' : 'Frau') ?? '';

$stmt    = $pdo->prepare($query);
$success = $stmt->execute([
    ':id'          => $user['id'],
    ':email'        => $user['email'],
    ':firstname'    => $user['first_name'],
    ':lastname'     => $user['last_name'],
    ':city'         => $user['city'],
    ':zipcode'      => $user['post_code'],
    ':country'      => $user['country'],
    ':street'       => $user['address'],
    ':name'         => 'transaction.php',
    ':status'       => $user['status'],
    ':source'       => 'manually triggered',
    ':salutation'   => $salutation,
    ':birthdate'    => $birthdate,
    ':title'        => $user['title'],
    ':history'      => "TransaktionsId: " . $user['transaction_id'] . "\nTelefon: " . $user['phone'] . "\nToken: " . $user['token'] . "\nAmount: €" . $user['amount'] . "\n" . $user['meta_info']['message'],
    ':userid'       => $user['email'],
    ':username'     => $user['email'],
    ':password'     => "oxQWRtaW",
    ':onetimetoken' => $user['token'],
    ':access_token'  => $user['token']
]);
//echo $stmt->queryString . "\n";
if ($success) {
    http_response_code(200); // ✅ Erfolg
   // echo "Importiert: Supporter-ID " . ($user['id'] ?? 'unbekannt') . "\n";
} else {
    http_response_code(400);
    // ❌ Fehler beim SQL-Execute
   // echo "Fehler beim Import: ";
   // print_r($stmt->errorInfo());
}
//echo "\nImport abgeschlossen.\n";
