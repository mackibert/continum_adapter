<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';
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
$tid = $_GET['transaction_id'];

if (empty($tid)) {
    die("Transaktions-ID fehlt.");
}
echo("Importiere Transaktion " . $tid . "\n");
// --- Verbindung zur Datenbank ---
$pdo = new PDO("mysql:host=localhost;dbname=DHSADAPTER_STAGE;charset=utf8mb4", "DHSADAPTER_STAGE_dbu_2", "Chah8Fei:nooKah%");
//$pdo = new PDO("mysql:host=adapter.herzstiftung.de;dbname=DHSADAPTER_TEST;charset=utf8mb4", "admin", "1303mack");
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// --- API-Konfiguration ---
$url  = "https://api.fundraisingbox.com/v1/transactions.json?criteria[token]=" . $tid;
$auth = dhsRequiredEnv('DHS_MIGRATED_CRONS_TCHECK_TRANSACTION_PHP_4F747F76_AUTH_1'); // Base64-codierter API-Key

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

if ($response === false) {
    die("cURL-Fehler: " . curl_error($ch));
}

//echo "HTTP-Code: $httpcode\n";

$data = json_decode($response, true);
if (!isset($data['data']) || empty($data['data'])) {
    die("Keine Transaktionen gefunden oder ungültige Antwort.\n");
}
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


// --- Insert into frbobject table ---
$frbQuery = "
    INSERT INTO frbobject (
        id, address, amount, bank_account_owner, bank_country, bank_iban,
        birthday, city, country, created_at, currency, email,
        fb_donation_id, fb_recurring_payment_id, first_name, last_name,
        mandate_reference_id, mandate_signature_date, mandate_transaction_type,
        phone, post_code, rhythm, salutation, source_name, title, token,
        transaction_id, fb_donation_custom_fields, nachricht, receipt_status,
        fb_source_id, fb_type_id, timestamp
    ) VALUES (
        :id, :address, :amount, :bank_account_owner, :bank_country, :bank_iban,
        :birthday, :city, :country, :created_at, :currency, :email,
        :fb_donation_id, :fb_recurring_payment_id, :first_name, :last_name,
        :mandate_reference_id, :mandate_signature_date, :mandate_transaction_type,
        :phone, :post_code, :rhythm, :salutation, :source_name, :title, :token,
        :transaction_id, :fb_donation_custom_fields, :nachricht, :receipt_status,
        :fb_source_id, :fb_type_id, :timestamp
    )
    ON DUPLICATE KEY UPDATE
        address = VALUES(address),
        amount = VALUES(amount),
        bank_account_owner = VALUES(bank_account_owner),
        bank_country = VALUES(bank_country),
        bank_iban = VALUES(bank_iban),
        birthday = VALUES(birthday),
        city = VALUES(city),
        country = VALUES(country),
        currency = VALUES(currency),
        email = VALUES(email),
        fb_donation_id = VALUES(fb_donation_id),
        fb_recurring_payment_id = VALUES(fb_recurring_payment_id),
        first_name = VALUES(first_name),
        last_name = VALUES(last_name),
        mandate_reference_id = VALUES(mandate_reference_id),
        mandate_signature_date = VALUES(mandate_signature_date),
        mandate_transaction_type = VALUES(mandate_transaction_type),
        phone = VALUES(phone),
        post_code = VALUES(post_code),
        rhythm = VALUES(rhythm),
        salutation = VALUES(salutation),
        source_name = VALUES(source_name),
        title = VALUES(title),
        token = VALUES(token),
        transaction_id = VALUES(transaction_id),
        fb_donation_custom_fields = VALUES(fb_donation_custom_fields),
        nachricht = VALUES(nachricht),
        receipt_status = VALUES(receipt_status),
        fb_source_id = VALUES(fb_source_id),
        fb_type_id = VALUES(fb_type_id),
        timestamp = VALUES(timestamp)
";

$frbStmt = $pdo->prepare($frbQuery);
$frbStmt->execute([
    ':id' => $user['id'],
    ':address' => $user['address'],
    ':amount' => $user['amount'],
    ':bank_account_owner' => $user['bank_account_owner'],
    ':bank_country' => $user['bank_country'],
    ':bank_iban' => $user['bank_iban'],
    ':birthday' => $user['birthday'],
    ':city' => $user['city'],
    ':country' => $user['country'],
    ':created_at' => $user['created_at'],
    ':currency' => $user['currency'],
    ':email' => $user['email'],
    ':fb_donation_id' => $user['fb_donation_id'],
    ':fb_recurring_payment_id' => $user['fb_recurring_payment_id'],
    ':first_name' => $user['first_name'],
    ':last_name' => $user['last_name'],
    ':mandate_reference_id' => $user['mandate_reference_id'],
    ':mandate_signature_date' => $user['mandate_signature_date'],
    ':mandate_transaction_type' => $user['mandate_transaction_type'],
    ':phone' => $user['phone'],
    ':post_code' => $user['post_code'],
    ':rhythm' => $user['interval'],
    ':salutation' => $salutation,
    ':source_name' => $user['source_name'],
    ':title' => $user['title'],
    ':token' => $user['token'],
    ':transaction_id' => $user['transaction_id'],
    ':fb_donation_custom_fields' => json_encode($user['fb_donation_custom_fields']),
    ':nachricht' => $user['meta_info']['message'] ?? null,
    ':receipt_status' => $user['receipt_status'],
    ':fb_source_id' => $user['fb_source_id'],
    ':fb_type_id' => $user['fb_type_id'],
    ':timestamp' => date('Y-m-d', strtotime($user['created_at']))
]);