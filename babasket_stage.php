<?php
require_once __DIR__ . '/config/bootstrap.php';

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

// Umgebungsvariablen laden
$db_address = "app01-live";
$db_name    = "DHSADAPTER_STAGE";
$db_user    = dhsRequiredEnv('DHS_MIGRATED_BABASKET_STAGE_PHP_F760E9DD_DB_USER_1');
$db_pass    = dhsRequiredEnv('DHS_MIGRATED_BABASKET_STAGE_PHP_F760E9DD_DB_PASS_1');
$port       = 3306;

$position = 0;

$mysqli = new mysqli($db_address, $db_user, $db_pass, $db_name);

if ($mysqli -> connect_errno) {
  exit();
}

$mysqli->set_charset('utf8mb4');

// Variablen initialisieren
$target = "groupedList";
if (isset($_GET['target'])) {
    $target = $_GET['target'];
} 

if (isset($_GET['sessionId'])) {
    $sessionId = $_GET['sessionId'];
} else {
    // IGNORE
}

if (isset($_GET['id'])) {
    $id = $_GET['id'];
}

if (isset($_GET['sessionId'])) {
    $sessionId = $_GET['sessionId'];
}

if (isset($_GET['amount'])) {
    $amount = $_GET['amount'];
}

if (isset($_GET['column'])) {
    $column = $_GET['column'];
}

if (isset($_GET['address'])) {
    $address = $_GET['address'];
}

if (isset($_GET['articleNumber'])) {
    $aSQL = ("select * from itemba where item_id='" . $_GET['articleNumber'] . "'");
    $itemPresent = $mysqli->query($aSQL);

    foreach ($itemPresent as $row) { 
        $aId = $row["id"];
    }
    $articleNumber = $aId;
    $position = $aId;
}

/********************************
Tabellen: itemba, babaskets, baaddress
*/

// ENDPOINTS
if ($target=="groupedList") {
    $selectSQL = ("select * from itemba order by category");
    $itemPresent = $mysqli->query($selectSQL);
    $result = array();
    
    foreach ($itemPresent as $row) { 
        $imagename = $row["imagename"];
    //    $imagename = str_replace(".jpg", "", $row["imagename"]);
    //    $imagename = str_replace(".JPG", "", $imagename);
    //    $imagename = "https://adapter.herzstiftung.de/serverimages/cdn/" . $row["item_id"];

        $sichtbar = $row["is_sichtbar"];
        if ($sichtbar==1) {
            $sichtbar = "x";
        } else {
            $sichtbar = $row["is_sichtbar"];
        }

        $i = array('name' => $row["name"], 'stand' => $row["stand"], 'category' => $row["category"],  'isSichtbar' => $sichtbar, 'imagename' => $imagename, 'id' => $row["id"], 'item_id' => $row["item_id"], 'stand' => $row["stand"], 'content' => $row["content"]);
        array_push($result, $i);
    }
    echo json_encode($result); 

}



if ($target=="list") {
    $selectSQL = ("select b.id as id, b.amount as amount, i.imagename as imagename from babaskets b, itemba i  where b.id=i.item_id and b.session='" . $sessionId . "' order by b.ts");
    $itemPresent = $mysqli->query($selectSQL);
    $result = array();

    foreach ($itemPresent as $row) {
        $i = array('itemId' => $row["id"], 'amount' => $row["amount"], 'imagename' => $row["imagename"]);
        array_push($result, $i);
    }
    echo json_encode($result);
}


if ($target=="address") {
//    if ($address=="recipient") {
	// ignore, do not set recipient here
//    } else {
	$selectSQL = ("select * from baaddress where session='" . $sessionId . "'");
	$itemPresent = $mysqli->query($selectSQL);
	$hits = $itemPresent->num_rows;

	    if ($hits>0) {
	        $createSQL = ("update baaddress set " . $column . "='" . $address . "' where session='" . $sessionId . "'");
	    } else {
	        $createSQL = ("insert into baaddress (session, " . $column . ") values ('" . $sessionId . "', '" . $address . "')");
	    }
	//echo $createSQL;
	if ($mysqli->query($createSQL) === TRUE) {
	} else {
	echo   "Error: " . $createSQL . "<br>" . $mysqli->error;
	}
//    }
}


if ($target=="fulladdress") {
	if ($address=="recipient") {
		// ignore, do not set recipient here
	} else {
		$selectSQL = ("select * from baaddress where session='" . $sessionId . "'");
		$itemPresent = $mysqli->query($selectSQL);
		$hits = $itemPresent->num_rows;

		if ($hits>0) {
			$createSQL = ("update baaddress set " . $column . "='" . $address . "' where session='" . $sessionId . "'");
		} else {
			$createSQL = ("insert into baaddress (session, " . $column . ") values ('" . $sessionId . "', '" . $address . "')");
		}
		if ($mysqli->query($createSQL) === TRUE) {
		} else {
			echo   "Error: " . $createSQL . "<br>" . $mysqli->error;
		}
    }
}


if ($target=="shop") {
    /*
    if (isset($articleNumber)) {
        $id = $articleNumber;
    } else {
        $id = getItem($_GET['id']);
    }
    */

    $selectSQL = ("select * from babaskets where session='" . $sessionId . "' and id='" . $_GET['articleNumber'] . "'");
    $itemPresent = $mysqli->query($selectSQL);
    $hits = $itemPresent->num_rows;
    if (!is_numeric($amount)) {
	    $amount=0;
	}
    if ($hits>0) {
        $createSQL = ("update babaskets set amount=" . $amount . ", position=" . $position . " where session='" . $sessionId . "' and id ='" . $_GET['articleNumber'] . "'");
    } else {
        $createSQL = ("insert into babaskets (session, id, position, amount) values ('" . $sessionId . "','" . $_GET['articleNumber'] . "','" . $position . "', " . $amount . ")");
    }
    if ($mysqli->query($createSQL) === TRUE) {
    } else {
	if ($hits>0) {
        	$createSQL = ("update babaskets set amount=0 where session='" . $sessionId . "' and id ='" . $_GET['articleNumber'] . "'");
    	} else {
        	$createSQL = ("insert into babaskets (session, id, position, amount) values ('" . $sessionId . "','" . $_GET['articleNumber'] . "','" . $position . "', 0)");
    	}
        //echo   "Error: " . $createSQL . "<br>" . $mysqli->error;
    }

}


if ($target=="storeAddress") {
    $selectSQL = ("select * from baaddress where session='" . $sessionId . "'");
    //echo $selectSQL;
    $itemPresent = $mysqli->query($selectSQL);
    $hits = $itemPresent->num_rows;

    if ($hits>0) {
        $createSQL = ("update baaddress set firstname='" . $_GET['firstname'] . "' where session='" . $sessionId . "'");
    } else {
        $createSQL = ("insert into baaddress (session, firstname, lastname) values ('" . $sessionId . "','" . $_GET['firstname'] . "', '" . $_GET['lastname'] . "')");
    }
    if ($mysqli->query($createSQL) === TRUE) {
    } else {
        echo   "Error: " . $createSQL . "<br>" . $mysqli->error;
    }
}


if ($target=="item") {
    $selectSQL = ("select * from itemba where item_id='" . $id . "'");
    $itemPresent = $mysqli->query($selectSQL);
    $result = array();
    
    foreach ($itemPresent as $row) { 
        $i = array('id' => $row["id"], 'itemId' => $row["item_id"], 'name' => $row["name"], 'imagename' => $row["imagename"]);
        array_push($result, $i);
    }

    echo json_encode($result);
}


if ($target=="data") {
    $selectSQL = ("select * from baaddress where session='" . $sessionId . "'");
    $itemPresent = $mysqli->query($selectSQL);
    $result = array();
    
    foreach ($itemPresent as $row) { 
//        $i = array('company' => $row["company"], 'title' => $row["title"]);
        array_push($result, array('company' => $row["company"]));
        array_push($result, array('title' => $row["title"]));
        array_push($result, array('firstname' => $row["firstname"]));
    }
    
    echo json_encode($result);
}
$mysqli -> close();


function getItem($id) {
    global $mysqli;
    echo "ID: " . $id;
    $returner = 0;
    $item_id = $mysqli->real_escape_string($id); // $id enthält die gewünschte Artikelnummer
    $selectSQL = "SELECT item_id FROM itemba WHERE id = '$item_id'";
    $result = $mysqli->query($selectSQL);

    if ($result) {
        while ($row = $result->fetch_assoc()) {
            print_r($row);
            echo "Item ID: " . $row["item_id"];
            $returner = $row["item_id"];
        }
    } else {
        echo "Fehler bei der Abfrage: " . $mysqli->error;
    }
    return $returner;
}
?>
