<?php
require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

// Definiere erlaubte Origins für CORS-Sicherheit
$allowed_origins = [
    'https://herzstiftung.de',
    'https://www.herzstiftung.de',
    'https://beauftragte-herzstiftung-dev.datafarm.de',
    'https://beauftragte-herzstiftung-stage.datafarm.de',
    'https://www.beauftragte-herzstiftung.de',
    'https://beauftragte-herzstiftung.de',
    'https://adapter.herzstiftung.de',
    'https://adapter-alternate.herzstiftung.de',
    'https://stage.herzstiftung.de',
    'https://dev.herzstiftung.de',
    'http://localhost:3000', // für lokale Entwicklung
    'http://localhost:8080'  // für lokale Entwicklung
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
    error_log("CORS DEBUG: Kein HTTP_ORIGIN Header empfangen");
    // Setze dennoch CORS-Headers für alle Fälle
    header("Access-Control-Allow-Origin: " . $allowed_origins[0]);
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

$db_name = "DHSADAPTER_STAGE";
$log     = "BB DB set\n";

if (isset($_SERVER['HTTP_REFERER'])) {
    if (strpos($_SERVER['HTTP_REFERER'], "stage") !== false) {
        $db_name = "BB_STAGE";
        $log .= "Stage DB detected\n";
    } else if (strpos($_SERVER['HTTP_REFERER'], "dev") !== false) {
        $db_name = "BB_DEV";
        $log .= "Dev DB detected\n";
    }
}

if (isset($_GET['db_name'])) {
    $log .= "OVERRULED";
    $db_name = $_GET['db_name'];
}

if (isset($_GET['env'])) {
    $log .= "OVERRULED 2";
    $db_name = $_GET['env'];
}
if ($db_name == "stage") {
    $db_name = "BB_STAGE";
}
$db_name = "DHSADAPTER_STAGE";

$log .= "DB: " . $db_name . "\n";

/*
$db_address = "87.106.153.72";
$db_user    = dhsRequiredEnv('DHS_MIGRATED_BA_BABASKET_PHP_EE1452D5_DB_USER_1');
$db_pass    = dhsRequiredEnv('DHS_MIGRATED_BA_BABASKET_PHP_EE1452D5_DB_PASS_1');
$port	    = 24964;
*/
$db_address = "app01-live";
$db_user    = dhsRequiredEnv('DHS_MIGRATED_BA_BABASKET_PHP_EE1452D5_DB_USER_2');
$db_pass    = dhsRequiredEnv('DHS_MIGRATED_BA_BABASKET_PHP_EE1452D5_DB_PASS_2');
$port       = 3306;

$mysqli = new mysqli($db_address, $db_user, $db_pass, $db_name, $port);

if ($mysqli->connect_errno) {
    //echo "Trying " . $db_address . " " . $db_name;
    //echo "Failed to connect to MySQL: " . $mysqli -> connect_error;
    exit();
}

$target = "";
if (isset($_GET['target'])) {
    $target = $_GET['target'];
} else {
    $target = "groupedList";
}

$sessionId = "";
if (isset($_GET['sessionId'])) {
    $sessionId = $_GET['sessionId'];
}

$id = "";
if (isset($_GET['id'])) {
    $id = $_GET['id'];
}

$articleNumber = "";
if (isset($_GET['articleNumber'])) {
    $articleNumber = $_GET['articleNumber'];
}

$amount = 0;
if (isset($_GET['amount'])) {
    $amount = $_GET['amount'];
}

$column = "";
if (isset($_GET['column'])) {
    $column = $_GET['column'];
}

$address = "";
if (isset($_GET['address'])) {
    $address = $_GET['address'];
}

appendLog($sessionId, "Target: " . $target);

if ($target == "groupedList") {
    $selectSQL   = ("select * from ba_shop_item order by id * 1");
    $itemPresent = $mysqli->query($selectSQL);

    $result = [];

    foreach ($itemPresent as $row) {
        $imagename = $row["imagename"];
        $imagename = str_replace(".jpg", "", $row["imagename"]);
        $imagename = str_replace(".JPG", "", $imagename);
        $imagename = "https://adapter.herzstiftung.de/serverimages/cdn/" . $row["item_id"];
        $i         = ['name' => $row["name"], 'stand' => $row["stand"], 'category' => $row["category"], 'isSichtbar' => $row["is_sichtbar"], 'imagename' => $imagename, 'id' => $row["id"], 'item_id' => $row["item_id"], 'stand' => $row["stand"]];
        array_push($result, $i);
    }

    appendLog($sessionId, print_r($result, true));
    echo json_encode($result);

}

if ($target == "loadItem") {

    echo var_dump($_GET);

    $id               = urldecode($_GET['id'] ?? '');
    $title            = urldecode($_GET['title'] ?? '');
    $content          = urldecode($_GET['content'] ?? '');
    $article_id       = urldecode($_GET['article_id'] ?? '');
    $status           = urldecode($_GET['status'] ?? '');
    $preview_image    = urldecode($_GET['preview_image'] ?? '');
    $position_id      = urldecode($_GET['position_id'] ?? '');
    $private          = urldecode($_GET['private'] ?? '');
    $nid              = urldecode($_GET['nid'] ?? '');
    $pdf              = urldecode($_GET['preview_image'] ?? '');
    $shipping         = urldecode($_GET['shipping'] ?? '');
    $product_type     = urldecode($_GET['product_type'] ?? '');
    $product_category = urldecode($_GET['product_category'] ?? '');
    $orderable        = urldecode($_GET['orderable'] ?? '');

    $createSQL = (
        "INSERT INTO ba_shop_item (
        id,
        name,
        description,
        item_id,
        is_sichtbar,
        imagename,
        stand,
        uid,
        nid,
        imagebase,
        image,
        pdfbase,
        content,
        shipping,
        type,
        category,
        sorting,
        is_bestellbar,
        ispdf,
        metadescription
    ) VALUES (
        '$id',
        '$title',
        '$content',
        '$article_id',
        '$status',
        '$preview_image',
        '$position_id',
        '$private',
        '$nid',
        '$pdf',
        '$preview_image',
        '$pdf',
        '$content',
        '$shipping',
        '$product_type',
        '$product_category',
        0,
        '$orderable',
        1,
        ''
    )"
    );

    if ($mysqli->query($createSQL) === true) {
        appendLog($sessionId, print_r($result, true));
        echo json_encode(["status" => "OK", "message" => "Item gespeichert."]);
    } else {
        appendLog($sessionId, print_r($result, true));
        echo json_encode(["status" => "ERROR", "message" => $$mysqli->error]);
    }
}

if ($target == "delete") {
    $truncateSQL = ("truncate table ba_shop_item");
    if ($mysqli->query($truncateSQL) === true) {
        appendLog($sessionId, $truncateSQL);

    } else {
        appendLog($sessionId, $truncateSQL);
        echo json_encode(["status" => "ERROR", "message" => $mysqli->error]);
    }

}

if ($target == "list") {
    if (empty($sessionId)) {
        http_response_code(404);
        appendLog($sessionId, print_r($result, true));
        die("Error: sessionId parameter missing");
    }

    $selectSQL = (
        "select b.id as b_id, b.amount,
                i.name, i.imagename, i.item_id
         from babaskets b
         join ba_shop_item i
         on b.id = i.item_id
         where b.session = ?"
    );
    $stmt = $mysqli->prepare($selectSQL);
    if (! $stmt) {
        http_response_code(500);
        die("DB prepare error: " . $mysqli->error);
    }
    $stmt->bind_param("s", $sessionId);
    $stmt->execute();
    $itemPresent = $stmt->get_result();

    $result = [];

    while ($row = $itemPresent->fetch_assoc()) {
        $i = [
            'itemId'    => $row["b_id"],
            'amount'    => $row["amount"],
            'name'      => $row["name"],
            'imagebase' => $row["imagename"],
        ];
        array_push($result, $i);
    }

    appendLog($sessionId, print_r($result, true));
    header("Content-Type: application/json");
    echo json_encode($result);
}

if ($target == "address") {

    $selectSQL   = ("select * from baaddress where session='" . $sessionId . "'");
    $itemPresent = $mysqli->query($selectSQL);
    $hits        = $itemPresent->num_rows;

    if ($hits > 0) {
        $createSQL = ("update baaddress set " . $column . "='" . $address . "' where session='" . $sessionId . "'");
    } else {
        $createSQL = ("insert into baaddress (session, " . $column . ") values ('" . $sessionId . "', '" . $address . "')");
    }
    //echo $createSQL;
    if ($mysqli->query($createSQL) === true) {
        appendLog($sessionId, $createSQL);
    } else {
        appendLog($sessionId, $createSQL);
        echo "Error: " . $createSQL . "<br>" . $mysqli->error;
    }

    appendLog($sessionId, "OK");
    echo json_encode(["status" => "OK", "message" => ""]);

}

if ($target == "fulladdress") {

    $sessionId = $_GET['sid'];

    $selectSQL   = ("select * from baaddress where session='" . $sessionId . "'");
    $itemPresent = $mysqli->query($selectSQL);
    $hits        = $itemPresent->num_rows;

    if ($hits > 0) {
        $createSQL = ("update baaddress set " . $column . "='" . $address . "' where session='" . $sessionId . "'");
    } else {
        $createSQL = ("insert into baaddress (session, " . $column . ") values ('" . $sessionId . "', '" . $address . "')");
    }
    //echo $createSQL;
    if ($mysqli->query($createSQL) === true) {
        appendLog($sessionId, $createSQL);
    } else {
        appendLog($sessionId, $createSQL);
        echo "Error: " . $createSQL . "<br>" . $mysqli->error;
    }

}

if ($target == "shop") {

    if (isset($articleNumber)) {
        $id = $articleNumber;
    }
    if (! isset($id)) {
        appendLog($sessionId, "No ID given for shop operation");
    } else {
        appendLog($sessionId, "--" . $db_name . "-----\nID: " . $id);
    }
    $selectSQL = ("select * from babaskets where session='" . $sessionId . "' and id='" . $id . "'");
    //echo $selectSQL;
    $itemPresent = $mysqli->query($selectSQL);
    $hits        = $itemPresent->num_rows;
    if (! is_numeric($amount)) {
        $amount = 0;
        appendLog($sessionId, "Currently: " . $amount);
    }
    if ($hits > 0) {
        $createSQL = ("update babaskets set amount=" . $amount . " where session='" . $sessionId . "' and id ='" . $id . "'");
        appendLog($sessionId, "Update: " . $amount);
    } else {
        $createSQL = ("insert into babaskets (session, id, amount) values ('" . $sessionId . "','" . $id . "', " . $amount . ")");
        appendLog($sessionId, "Insert: " . $amount);
    }
    if ($mysqli->query($createSQL) === true) {
    } else {
        if ($hits > 0) {
            $createSQL = ("update babaskets set amount=0 where session='" . $sessionId . "' and id ='" . $id . "'");
            appendLog($sessionId, $createSQL);
        } else {
            $createSQL = ("insert into babaskets (session, id, amount) values ('" . $sessionId . "','" . $id . "', 0)");
            appendLog($sessionId, $createSQL);
        }
        //echo   "Error: " . $createSQL . "<br>" . $mysqli->error;
    }
    appendLog($sessionId, "---");

}

if ($target == "storeAddress") {
    $selectSQL = ("select * from baaddress where session='" . $sessionId . "'");
    appendLog($sessionId, $selectSQL);
    $itemPresent = $mysqli->query($selectSQL);
    $hits        = $itemPresent->num_rows;

    if ($hits > 0) {
        $createSQL = ("update baaddress set firstname='" . $_GET['firstname'] . "' where session='" . $sessionId . "'");
    } else {
        $createSQL = ("insert into baaddress (session, firstname, lastname) values ('" . $sessionId . "','" . $_GET['firstname'] . "', '" . $_GET['lastname'] . "')");
    }
    if ($mysqli->query($createSQL) === true) {
        appendLog($sessionId, $createSQL);
    } else {
        appendLog($sessionId, "failed");
        echo "Error: " . $createSQL . "<br>" . $mysqli->error;
    }
}

if ($target == "item") {
    $selectSQL   = ("select * from ba_shop_item where item_id='" . $id . "'");
    $itemPresent = $mysqli->query($selectSQL);

    $result = [];

    foreach ($itemPresent as $row) {
        $i = ['id' => $row["id"], 'itemId' => $row["item_id"], 'name' => $row["name"], 'imagename' => $row["imagename"]];
        array_push($result, $i);
    }

    appendLog($sessionId, print_r($result, true));
    echo json_encode($result);
}

if ($target == "data") {
    $selectSQL   = ("select * from baaddress where session='" . $sessionId . "'");
    $itemPresent = $mysqli->query($selectSQL);

    $result = [];

    foreach ($itemPresent as $row) {
//        $i = array('company' => $row["company"], 'title' => $row["title"]);
        array_push($result, ['company' => $row["company"]]);
        array_push($result, ['title' => $row["title"]]);
        array_push($result, ['firstname' => $row["firstname"]]);
    }
    appendLog($sessionId, print_r($result, true));
    echo json_encode($result);
}
$mysqli->close();

function appendLog($sessionId, $log)
{
    $logFile = __DIR__ . '/logs/ba-' . $sessionId . '.log';
    //echo "Logging to: " . $logFile . "\n";
    $logContent = "=== BA-TEST " . date('Y-m-d H:i:s') . " ===\n" . $log . "\n";
    file_put_contents($logFile, $logContent, FILE_APPEND);
}
