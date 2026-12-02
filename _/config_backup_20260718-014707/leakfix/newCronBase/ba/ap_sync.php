<?php
// Basis-Includes
require_once __DIR__ . '/../env_loader.php';
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';
include $project_root . 'helper/dbNav.php';
$debug = dhsDebug(); // 0 = Produktion, 1 = Dry-Run (via --debug=1, DHS_DEBUG=1 oder APP_DEBUG=1 in .env)

$cnt = 0;
$message  = "";
$mailtext = "";

$table = "ap";
$basetable = "aktionspartner_adressen";
$keyfield = "ID";


$message .= "==========================================\n";
$message .= "AP-Sync\n";
$message .= "------------------------------------------\n";

// LANDKREISE KOPIEREN
$exp = "truncate table landkreise";
if (mysqli_query($dbAdapter, $exp)) {
    $message .= "landkreise-Table swiped<br/>";
} else {
    $message = "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}
echo("1");
$exp = "truncate table lksk";
if (mysqli_query($dbAdapter, $exp)) {
    $message .= "landkreise-Table swiped<br/>";
} else {
    $message = "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}
echo("2");
$re2 = mysqli_query($dbNav, "SELECT * FROM Landkreise");
while($i2=mysqli_fetch_assoc($re2)) {
    $u=array();
    foreach($i2 as $k=>$v) if($k!=$keyfield) $u[]="$k='$v'";
    mysqli_query($dbAdapter, "INSERT INTO landkreise (".implode(',',array_keys($i2)).") VALUES ('".implode("','",$i2)."') ON DUPLICATE KEY UPDATE ".implode(',',$u));
}
echo("3");
$re2 = mysqli_query($dbNav, "SELECT * FROM Landkreise");
while($i2=mysqli_fetch_assoc($re2)) {
    $u=array();
    foreach($i2 as $k=>$v) if($k!=$keyfield) $u[]="$k='$v'";
    mysqli_query($dbAdapter, "INSERT INTO lksk (".implode(',',array_keys($i2)).") VALUES ('".implode("','",$i2)."') ON DUPLICATE KEY UPDATE ".implode(',',$u));
}
echo("4");


// AP KOPIEREN
$exp = "truncate table " . $table;
if (mysqli_query($dbAdapter, $exp)) {
    $message .= $table . "-Table swiped<br/>";
} else {
    $message .= "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}
echo("5");
/*
$re = mysqli_query($dbNav, "SELECT * FROM " . $basetable);
while($i=mysqli_fetch_assoc($re)) {
    $u=array();
    foreach($i as $k=>$v) if($k!=$keyfield) $u[]="$k='$v'";
    $sql = "INSERT INTO " . $table . " (".implode(',',array_keys($i)).") VALUES ('".implode("','",$i)."') ON DUPLICATE KEY UPDATE ".implode(',',$u);
//    $sql2 = 'INSERT INTO ' . $table . ' ('.implode(",",array_keys($i)).') VALUES ("'.implode('","',$i).'") ON DUPLICATE KEY UPDATE '.implode(",",$u);
//    echo $sql2;

    mysqli_query($dbAdapter, $sql);
}
*/

// Hole alle Daten aus der Basistabelle
$re = mysqli_query($dbNav, "SELECT * FROM `" . $basetable . "`");

if (!$re) {
    die("Fehler bei SELECT: " . mysqli_error($dbNav));
}

$okCount = 0;
$errCount = 0;
while ($i = mysqli_fetch_assoc($re)) {
    $columns = array();
    $values = array();
    $updates = array();

    foreach ($i as $k => $v) {
        // Felder backticken
        $columns[] = "`" . $k . "`";

        // Werte escapen
        $escaped = mysqli_real_escape_string($dbAdapter, $v);
        $values[] = "'" . $escaped . "'";

        // Update-Teil nur für Felder außer dem Schlüssel
        if ($k !== $keyfield) {
            $updates[] = "`" . $k . "` = '" . $escaped . "'";
        }
    }

    // Baue Query zusammen
    $sql = "INSERT INTO `" . $table . "` (" . implode(", ", $columns) . ") "
         . "VALUES (" . implode(", ", $values) . ") "
         . "ON DUPLICATE KEY UPDATE " . implode(", ", $updates);
    if ($i['email_vorhanden']=="leotillmann@web.de") {
        echo "SQL: " . $sql . "<br>\n";
    }
    // Ausführen und Fehler prüfen
    if (!mysqli_query($dbAdapter, $sql)) {
        echo "Fehler bei INSERT/UPDATE: " . $i[$keyfield] . " (" . $i['email_vorhanden'] . ") <br>\n";
        $errCount++;
    } else {
        // Erfolg nur zaehlen (frueher: eine Log-Zeile pro Datensatz -> Log-Flut)
        $okCount++;
    }
}


echo "AP-Sync: " . $okCount . " Datensaetze OK, " . $errCount . " Fehler.<br>\n";
echo("6");
//$sql2 = ("SELECT * FROM " . $table);
//$result2 = $dbAdapter->query($sql2);
//foreach ($result2 as $row) {
    $sql3 = "update " . $table . " set city=ort, company1=firma1, company2=firma2, zipcode=plz, street=strasse, firstname=vorname, lastname=nachname, salutation=anrede, title=titel, nameaddition=name_zusatz, salutation2=briefanrede, email_present=email_vorhanden, memberid=kdnr, password=passwort, phone=telefon;";
    mysqli_query($dbAdapter, $sql3);
//}
echo("7");
echo($message);
$sql_admin = ("insert into logbook (job, message, full) values ('ap_sync', 'AP Synchronisiert', '" . $message . "')");
mysqli_query($dbAdapter, $sql_admin);

mysqli_close($dbNav);
mysqli_close($dbAdapter);




function getUmlauteArray() { 
    return array( 'Ã¼'=>'ü', 'Ã¤'=>'ä', 'Ã¶'=>'ö', 'Ã–'=>'Ö', 'ÃŸ'=>'ß', 'Ãœ'=>'Ü');
}

function fixeUmlaute($message) {
    //echo $message;
    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    } 
    return $message;
}



?>
