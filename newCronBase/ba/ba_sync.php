<?php
// Basis-Includes
require_once __DIR__ . '/../env_loader.php';
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';
include $project_root . 'helper/dbNav.php';

$debug = dhsDebug(); // 0 = Produktion, 1 = Dry-Run (via --debug=1, DHS_DEBUG=1 oder APP_DEBUG=1 in .env)
//------------------------------------------

$cnt = 0;
$message  = "";
$mailtext = "";

$table = "ap";
$basetable = "aktionspartner_adressen";
$keyfield = "ID";



$message .= "==========================================\n";
$message .= "BA-Sync\n";
$message .= "------------------------------------------\n";

// LANDKREISE KOPIEREN
$exp = "truncate table ba";
if (mysqli_query($dbAdapter, $exp)) {
    $message .= "landkreise-Table swiped<br/>";
} else {
    $message = "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}



$sql2 = ("SELECT * FROM Beauftragte"); 
$result2 = $dbNav->query($sql2);
foreach ($result2 as $row) {
    $password = $row['B_NR'];
    if (strlen($password)<4) {
        $password = "0" . $password;
    }
    echo "\n" . $row['B_NR'] . " " . $row['KDNR'] . " " . $row['ANR'] . " " . $row['TITEL'] . " " . $row['VORNAME'] . " " . $row['NACHNAME'];
    $sql3 = "insert into ba (baid,memberid,salutation,title,firstname,lastname,company1,company2,zipcode,city, street,phone,fax,mobile,email,country,password ,role,status,streetno,userid,addressaddition,maincontact,plzliste) values ('" . $row['B_NR'] . "','" . $row['KDNR'] . "','" . $row['ANR'] . "','" . $row['TITEL'] . "','" . $row['VORNAME'] . "','" . $row['NACHNAME'] . "','" . $row['FIRMBEZ1'] . "','" . $row['FIRMBEZ2'] . "','" . $row['PLZ_N'] . "','" . $row['ORT'] . "','" . $row['STRASSE'] . "','" . $row['TELEFON'] . "','" . $row['FAX'] . "','" . $row['HANDY'] . "','" . $row['EMAIL'] . "','','" . $password . "','','','','','','','');";
    mysqli_query($dbAdapter, $sql3);
}

$sql3 = ("update ba set email = memberid where email = ''"); 
$result2 = $dbAdapter->query($sql3);

$sql_admin = ("insert into logbook (job, message, full) values ('ba_sync', 'BA Synchronisiert', '" . $message . "')");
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
