<?php
// Basis-Includes
require_once __DIR__ . '/../env_loader.php';
include '/data/app/paths.php';
include $project_root . 'helper/connect.php';

$debug = dhsDebug(); // 0 = Produktion, 1 = Dry-Run (via --debug=1, DHS_DEBUG=1 oder APP_DEBUG=1 in .env)
/*
-Vortragsveranstaltung / Gesundheitstag
- Online-Seminar / Videobeitrag
- Telefonaktion / Telefonsprechstunde
- Radioaktion / Radiohörersprechstunde / Podcast
- Social-Media-Aktivität
- Kurs zur Rettung bei Herzstillstand
- Wiss. Fortbildung für Fachpersonal
- Materialauslage
 */

$cnt = 0;
$message = "";
$mailtext = "";
$actions = array();

$message .= "==========================================\n";
$message .= "Event-Catcher\n";
$message .= "------------------------------------------\n";



//////////////////////////////
// SWIPE TABLE
/*
$exp = "truncate table event";
if (mysqli_query($dbAdapter, $exp)) {
$message .= "Event-Table swiped<br/>";
} else {
$message = "-------\n";
$message .= $exp . "\n";
$message .= "Error sending " . $exp;
$message .= "-------" . "\n";
}
 */
$exp = "start transaction";
if (mysqli_query($dbAdapter, $exp)) {
    $message .= "TRANSACTION started<br/>";
} else {
    $message = "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}

$exp = "truncate table baaction";
if (mysqli_query($dbAdapter, $exp)) {
    $message .= "baactions-Table swiped<br/>";
} else {
    $message = "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}

//////////////////////////////
// RETRIEVE DATA
$exp = "";
$export = "";
$id = 0;
$current_date = date("Y-m-d");

/*
- Vortragsveranstaltung / Gesundheitstag  <-> termineDHS_vortrag, termineDHS_gesundheitstag
- Online-Seminar / Videobeitrag     <->
- Telefonaktion / Telefonsprechstunde   <-> termineDHS_telefonaktion, termineDHS_telefonaktion_mit, termineDHS_telefonaktion_nummer
- Radioaktion / Radiohörersprechstunde / Podcas- Social-Media-Aktivität
- Kurs zur Rettung bei Herzstillstand
- Wiss. Fortbildung für Fachpersonal     <-> termineDHS_seminar, termineDHS_schulung, termineDHS_fortbildung
- Materialauslage   <-> termineDHS_materialauslage

 */
$sql = ("SELECT * FROM aktionspartner_adressen order by kdnr asc");

$events = "";
$result = $dbNav->query($sql);
foreach ($result as $row) {

    $hat = false;

    if (isset($row)) {

	$id++;

        if ($row['vortrag'] == 1) {
            //storeAction($dbAdapter, $row['kdnr'], "Vortragsveranstaltung");
            storeAction($dbAdapter, $row['kdnr'], "Vortragsveranstaltung / Gesundheitstag");
            $events .= $row['kdnr'] . ": Vortragsveranstaltung / Gesundheitstag<br>";
            $hat=true;
            
        } else if ($row['gesundheitstag'] == 1) {
            //storeAction($dbAdapter, $row['kdnr'], "Gesundheitstag");
            storeAction($dbAdapter, $row['kdnr'], "Vortragsveranstaltung / Gesundheitstag");
            $events .= $row['kdnr'] . ": Vortragsveranstaltung / Gesundheitstag<br>";
            $hat=true;
            
        } else if ($row['schulungskurs'] == 1) {
            storeAction($dbAdapter, $row['kdnr'], "Vortragsveranstaltung / Gesundheitstag");
            $events .= $row['kdnr'] . ": Vortragsveranstaltung / Gesundheitstag<br>";
            $hat=true;
        }

        if ($row['seminar'] == 1) {
            storeAction($dbAdapter, $row['kdnr'], "Online-Seminar / Videobeitrag");
            $events .= $row['kdnr'] . ": Online-Seminar / Videobeitrag<br>";
            $hat=true;
        }
        /*
        if ($row['schulungskurs']==1) {
        storeAction($dbAdapter, $row['kdnr'], "Vortragsveranstaltung / Gesundheitstag");
        }
         */
        if ($row['telefonaktion'] == 1) {
            storeAction($dbAdapter, $row['kdnr'], "Telefonaktion / Telefonsprechstunde");
            $events .= $row['kdnr'] . ": Telefonaktion / Telefonsprechstunde<br>";
            $hat=true;
        }
        if ($row['hlw'] == 1) {
            storeAction($dbAdapter, $row['kdnr'], "Kurs zur Rettung bei Herzstillstand");
            $events .= $row['kdnr'] . ": Kurs zur Rettung bei Herzstillstand<br>";
            $hat=true;
        }
        if ($row['fortbildung'] == 1) {
            storeAction($dbAdapter, $row['kdnr'], "Wiss. Fortbildung für Fachpersonal");
            $events .= $row['kdnr'] . ": Wiss. Fortbildung für Fachpersonal<br>";
            $hat=true;
        }
        if ($row['materialauslage'] == 1) {
            storeAction($dbAdapter, $row['kdnr'], "Materialauslage");
            $events .= $row['kdnr'] . ": Materialauslage<br>";
            $hat=true;
        }
        if ($hat) {
            $events .= "<hr>";
        }


    }

}

/*
$sql = ("SELECT * FROM termineDHS where termineDHS_datumintern>='" . $current_date . "' or termineDHS_datum='Okt. 2021' or termineDHS_datum='Nov. 2021' or termineDHS_datum='Dez. 2021'"); // and termineDHS_rahmen!='Herzwochen' ");
//$sql = ("SELECT * FROM termineDHS where (termineDHS_datumintern>='" . $current_date . "' or termineDHS_datum='Okt. 2021' or termineDHS_datum='Nov. 2021' or termineDHS_datum='Dez. 2021') and termineDHS_rahmen!='Herzwochen' ");
$result = $dbEvents->query($sql);
foreach ($result as $row) {
if (isset($row)) {
echo "*";
$actions = "";
if ($row['termineDHS_gesundheitstag']==1) {
$actions .= "Vortragsveranstaltung / Gesundheitstag;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Vortragsveranstaltung / Gesundheitstag (Gesundheitstag)");
}
if ($row['termineDHS_vortrag']==1) {
$actions .= "Vortragsveranstaltung / Gesundheitstag;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Vortragsveranstaltung / Gesundheitstag (Vortrag)");
}
if ($row['termineDHS_online']==1) {
$actions .= "Online-Seminar / Videobeitrag;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Online-Seminar / Videobeitrag");
}
if ($row['termineDHS_telefonaktion']==1) {
$actions .= "Telefonaktion / Telefonsprechstunde;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Telefonaktion / Telefonsprechstunde");
}
if ($row['termineDHS_telefonaktion_mit']==1) {
$actions .= "Telefonaktion / Telefonsprechstunde;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Telefonaktion / Telefonsprechstunde");
}
if ($row['termineDHS_telefonaktion_nummer']==1) {
$actions .= "Telefonaktion / Telefonsprechstunde;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Telefonaktion / Telefonsprechstunde");
}
if ($row['termineDHS_schulung']==1) {
$actions .= "Kurs zur Rettung bei Herzstillstand;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Kurs zur Rettung bei Herzstillstand");
}
if ($row['termineDHS_fortbildung']==1) {
$actions .= "Wiss. Fortbildung für Fachpersonal;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Wiss. Fortbildung für Fachpersonal (Fortbildung)");
}
if ($row['termineDHS_seminar']==1) {
$actions .= "Wiss. Fortbildung für Fachpersonal;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Wiss. Fortbildung für Fachpersonal (Seminar)");
}
if ($row['termineDHS_schulung']==1) {
$actions .= "Wiss. Fortbildung für Fachpersonal;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Wiss. Fortbildung für Fachpersonal (Schulung)");
}
if ($row['termineDHS_materialauslage']==1) {
$actions .= "Materialauslage;";
storeAction($dbAdapter, $row['termineDHS_melder_kdnr'], "Materialauslage");
}

$id += 1;
$clean = strtolower(str_replace(" ", "", $row['termineDHS_ort']));
if ($row['termineDHS_datum']=="Okt. 2021") {
$starte = "Okt. 2021";
$starti = "2021-10-01";

$exp = "insert into event (id,clean, event_id,topic,date_intern, date_extern, time, address, zipcode, city, location, frame, description, speaker_1, address_1, topic_1, speaker_2, address_2, topic_2, speaker_3, address_3, topic_3, speaker_4, address_4, topic_4, speaker_5, address_5, topic_5, speaker_6, address_6, topic_6, speaker_7, address_7, topic_7, speaker_8, address_8, topic_8, speaker_9, address_9, topic_9, speaker_10, address_10, topic_10, lead, thema, memberid, actions) values (" . $id . ",'" . $clean . "'," . $row['termineDHS_ID'] . ",'" . $row['termineDHS_kategorie'] . "','" . $starti . "','" . $starte . "','','" . $row['termineDHS_strasse'] . "','" . $row['termineDHS_plz'] . "','" . $row['termineDHS_ort'] . "','" . str_replace(",", " - ", $row['termineDHS_lokalitaet']) . "','" . $row['termineDHS_rahmen'] . "','" . $row['termineDHS_beschreibung'] . "','" . $row['termineDHS_referent1_name'] . "','" . $row['termineDHS_referent1_adresse'] . "','" . $row['termineDHS_referent1_thema']  . "','" .  $row['termineDHS_referent2_name'] . "','" . $row['termineDHS_referent2_adresse'] . "','" . $row['termineDHS_referent2_thema']  . "','" .  $row['termineDHS_referent3_name'] . "','" . $row['termineDHS_referent3_adresse'] . "','" . $row['termineDHS_referent3_thema']  . "','" .  $row['termineDHS_referent4_name'] . "','" . $row['termineDHS_referent4_adresse'] . "','" . $row['termineDHS_referent4_thema'] . "','" .  $row['termineDHS_referent5_name'] . "','" . $row['termineDHS_referent5_adresse'] . "','" . $row['termineDHS_referent5_thema'] . "','" . $row['termineDHS_referent6_name'] . "','" . $row['termineDHS_referent6_adresse'] . "','" . $row['termineDHS_referent6_thema']  . "','" .  $row['termineDHS_referent7_name'] . "','" . $row['termineDHS_referent7_adresse'] . "','" . $row['termineDHS_referent7_thema']  . "','" .  $row['termineDHS_referent8_name'] . "','" . $row['termineDHS_referent8_adresse'] . "','" . $row['termineDHS_referent8_thema']  . "','" .  $row['termineDHS_referent9_name'] . "','" . $row['termineDHS_referent9_adresse'] . "','" . $row['termineDHS_referent9_thema'] . "','" .  $row['termineDHS_referent10_name'] . "','" . $row['termineDHS_referent10_adresse'] . "','" . $row['termineDHS_referent10_thema'] . "','" . $row['termineDHS_leitung_name'] . "','" . $row['termineDHS_thema'] . ",'" . $row['termineDHS_melder_kdnr'] . "','" . $actions . "');";
} else if ($row['termineDHS_datum']=="Nov. 2021") {
$starte = "Nov. 2021";
$starti = "2021-11-01";
$exp = "insert into event (id,clean, event_id,topic,date_intern, date_extern, time, address, zipcode, city, location, frame, description, speaker_1, address_1, topic_1, speaker_2, address_2, topic_2, speaker_3, address_3, topic_3, speaker_4, address_4, topic_4, speaker_5, address_5, topic_5, speaker_6, address_6, topic_6, speaker_7, address_7, topic_7, speaker_8, address_8, topic_8, speaker_9, address_9, topic_9, speaker_10, address_10, topic_10, lead, thema, memberid, actions) values (" . $id . ",'" . $clean . "'," . $row['termineDHS_ID'] . ",'" . $row['termineDHS_kategorie'] . "','" . $starti . "','" . $starte . "','','" . $row['termineDHS_strasse'] . "','" . $row['termineDHS_plz'] . "','" . $row['termineDHS_ort'] . "','" . str_replace(",", " - ", $row['termineDHS_lokalitaet']) . "','" . $row['termineDHS_rahmen'] . "','" . $row['termineDHS_beschreibung'] . "','" . $row['termineDHS_referent1_name'] . "','" . $row['termineDHS_referent1_adresse'] . "','" . $row['termineDHS_referent1_thema']  . "','" .  $row['termineDHS_referent2_name'] . "','" . $row['termineDHS_referent2_adresse'] . "','" . $row['termineDHS_referent2_thema']  . "','" .  $row['termineDHS_referent3_name'] . "','" . $row['termineDHS_referent3_adresse'] . "','" . $row['termineDHS_referent3_thema']  . "','" .  $row['termineDHS_referent4_name'] . "','" . $row['termineDHS_referent4_adresse'] . "','" . $row['termineDHS_referent4_thema'] . "','" .  $row['termineDHS_referent5_name'] . "','" . $row['termineDHS_referent5_adresse'] . "','" . $row['termineDHS_referent5_thema'] . "','" . $row['termineDHS_referent6_name'] . "','" . $row['termineDHS_referent6_adresse'] . "','" . $row['termineDHS_referent6_thema']  . "','" .  $row['termineDHS_referent7_name'] . "','" . $row['termineDHS_referent7_adresse'] . "','" . $row['termineDHS_referent7_thema']  . "','" .  $row['termineDHS_referent8_name'] . "','" . $row['termineDHS_referent8_adresse'] . "','" . $row['termineDHS_referent8_thema']  . "','" .  $row['termineDHS_referent9_name'] . "','" . $row['termineDHS_referent9_adresse'] . "','" . $row['termineDHS_referent9_thema'] . "','" .  $row['termineDHS_referent10_name'] . "','" . $row['termineDHS_referent10_adresse'] . "','" . $row['termineDHS_referent10_thema'] . "','" . $row['termineDHS_leitung_name'] . "','" . $row['termineDHS_thema'] . ",'" . $row['termineDHS_melder_kdnr'] . "','" . $actions . "');";
} else if ($row['termineDHS_datum']=="Dez. 2021") {
$starte = "Dez. 2021";
$starti = "2021-12-01";
$exp = "insert into event (id,clean, event_id,topic,date_intern, date_extern, time, address, zipcode, city, location, frame, description, speaker_1, address_1, topic_1, speaker_2, address_2, topic_2, speaker_3, address_3, topic_3, speaker_4, address_4, topic_4, speaker_5, address_5, topic_5, speaker_6, address_6, topic_6, speaker_7, address_7, topic_7, speaker_8, address_8, topic_8, speaker_9, address_9, topic_9, speaker_10, address_10, topic_10, lead, thema, memberid, actions) values (" . $id . ",'" . $clean . "'," . $row['termineDHS_ID'] . ",'" . $row['termineDHS_kategorie'] . "','" . $starti . "','" . $starte . "','','" . $row['termineDHS_strasse'] . "','" . $row['termineDHS_plz'] . "','" . $row['termineDHS_ort'] . "','" . str_replace(",", " - ", $row['termineDHS_lokalitaet']) . "','" . $row['termineDHS_rahmen'] . "','" . $row['termineDHS_beschreibung'] . "','" . $row['termineDHS_referent1_name'] . "','" . $row['termineDHS_referent1_adresse'] . "','" . $row['termineDHS_referent1_thema']  . "','" .  $row['termineDHS_referent2_name'] . "','" . $row['termineDHS_referent2_adresse'] . "','" . $row['termineDHS_referent2_thema']  . "','" .  $row['termineDHS_referent3_name'] . "','" . $row['termineDHS_referent3_adresse'] . "','" . $row['termineDHS_referent3_thema']  . "','" .  $row['termineDHS_referent4_name'] . "','" . $row['termineDHS_referent4_adresse'] . "','" . $row['termineDHS_referent4_thema'] . "','" .  $row['termineDHS_referent5_name'] . "','" . $row['termineDHS_referent5_adresse'] . "','" . $row['termineDHS_referent5_thema'] . "','" . $row['termineDHS_referent6_name'] . "','" . $row['termineDHS_referent6_adresse'] . "','" . $row['termineDHS_referent6_thema']  . "','" .  $row['termineDHS_referent7_name'] . "','" . $row['termineDHS_referent7_adresse'] . "','" . $row['termineDHS_referent7_thema']  . "','" .  $row['termineDHS_referent8_name'] . "','" . $row['termineDHS_referent8_adresse'] . "','" . $row['termineDHS_referent8_thema']  . "','" .  $row['termineDHS_referent9_name'] . "','" . $row['termineDHS_referent9_adresse'] . "','" . $row['termineDHS_referent9_thema'] . "','" .  $row['termineDHS_referent10_name'] . "','" . $row['termineDHS_referent10_adresse'] . "','" . $row['termineDHS_referent10_thema'] . "','" . $row['termineDHS_leitung_name'] . "','" . $row['termineDHS_thema'] . "','" . $row['termineDHS_melder_kdnr'] . "','" . $actions . "');";
} else {
$exp = "insert into event (id,clean, event_id,topic,date_intern, date_extern, time, address, zipcode, city, location, frame, description, speaker_1, address_1, topic_1, speaker_2, address_2, topic_2, speaker_3, address_3, topic_3, speaker_4, address_4, topic_4, speaker_5, address_5, topic_5, speaker_6, address_6, topic_6, speaker_7, address_7, topic_7, speaker_8, address_8, topic_8, speaker_9, address_9, topic_9, speaker_10, address_10, topic_10, lead, thema, memberid, actions) values (" . $id . ",'" . $clean . "'," . $row['termineDHS_ID'] . ",'" . $row['termineDHS_kategorie'] . "','" . $row['termineDHS_datumintern'] . "','" . $row['termineDHS_datum'] . "','" . $row['termineDHS_zeit'] . "','" . $row['termineDHS_strasse'] . "','" . $row['termineDHS_plz'] . "','" . $row['termineDHS_ort'] . "','" . str_replace(",", " - ", $row['termineDHS_lokalitaet']) . "','" . $row['termineDHS_rahmen'] . "','" . $row['termineDHS_beschreibung'] . "','" . $row['termineDHS_referent1_name'] . "','" . $row['termineDHS_referent1_adresse'] . "','" . $row['termineDHS_referent1_thema']  . "','" .  $row['termineDHS_referent2_name'] . "','" . $row['termineDHS_referent2_adresse'] . "','" . $row['termineDHS_referent2_thema']  . "','" .  $row['termineDHS_referent3_name'] . "','" . $row['termineDHS_referent3_adresse'] . "','" . $row['termineDHS_referent3_thema']  . "','" .  $row['termineDHS_referent4_name'] . "','" . $row['termineDHS_referent4_adresse'] . "','" . $row['termineDHS_referent4_thema'] . "','" .  $row['termineDHS_referent5_name'] . "','" . $row['termineDHS_referent5_adresse'] . "','" . $row['termineDHS_referent5_thema'] . "','" . $row['termineDHS_referent6_name'] . "','" . $row['termineDHS_referent6_adresse'] . "','" . $row['termineDHS_referent6_thema']  . "','" .  $row['termineDHS_referent7_name'] . "','" . $row['termineDHS_referent7_adresse'] . "','" . $row['termineDHS_referent7_thema']  . "','" .  $row['termineDHS_referent8_name'] . "','" . $row['termineDHS_referent8_adresse'] . "','" . $row['termineDHS_referent8_thema']  . "','" .  $row['termineDHS_referent9_name'] . "','" . $row['termineDHS_referent9_adresse'] . "','" . $row['termineDHS_referent9_thema'] . "','" .  $row['termineDHS_referent10_name'] . "','" . $row['termineDHS_referent10_adresse'] . "','" . $row['termineDHS_referent10_thema'] . "','" . $row['termineDHS_leitung_name'] . "','" . $row['termineDHS_thema'] . "','" . $row['termineDHS_melder_kdnr'] . "','" . $actions . "');";
}
//    $exp = "insert into event (id, event_id,topic,date_intern, date_extern, time, address, zipcode, city, location, frame, description, speaker_1, address_1, topic_1, speaker_2, address_2, topic_2, speaker_3, address_3, topic_3, speaker_4, address_4, topic_4, speaker_5, address_5, topic_5, lead, thema) values (" . $id . "," . $row['termineDHS_ID'] . ",'" . $row['termineDHS_kategorie'] . "','" . $row['termineDHS_datumintern'] . "','" . $row['termineDHS_datum'] . "','" . $row['termineDHS_zeit'] . "','" . $row['termineDHS_strasse'] . "','" . $row['termineDHS_plz'] . "','" . $row['termineDHS_ort'] . "','" . str_replace(",", " - ", $row['termineDHS_lokalitaet']) . "','" . $row['termineDHS_rahmen'] . "','" . $row['termineDHS_beschreibung'] . "','" . $row['termineDHS_referent1_name'] . "','" . $row['termineDHS_referent1_adresse'] . "','" . $row['termineDHS_referent1_thema']  . "','" .  $row['termineDHS_referent2_name'] . "','" . $row['termineDHS_referent2_adresse'] . "','" . $row['termineDHS_referent2_thema']  . "','" .  $row['termineDHS_referent3_name'] . "','" . $row['termineDHS_referent3_adresse'] . "','" . $row['termineDHS_referent3_thema']  . "','" .  $row['termineDHS_referent4_name'] . "','" . $row['termineDHS_referent4_adresse'] . "','" . $row['termineDHS_referent4_thema'] . "','" .  $row['termineDHS_referent5_name'] . "','" . $row['termineDHS_referent5_adresse'] . "','" . $row['termineDHS_referent5_thema'] . "','" . $row['termineDHS_leitung_name'] . "','" . $row['termineDHS_thema'] . "');";
//echo $exp . "\n";

mysqli_query($dbAdapter, "SET NAMES 'utf8'");
if (mysqli_query($dbAdapter, $exp)) {
$message = $id . " recorded: " . $row['termineDHS_datumintern'] . " " . $row['termineDHS_thema'] ;
} else {
$message = "-------\n";
$message .= $exp . "\n";
$message .= "Error sending " . $exp;
$message .= "-------" . "\n";
}
//echo $message . "\n";
}

}
 */

$exp = "commit";
if (mysqli_query($dbAdapter, $exp)) {
    $message .= $id . " items / TRANSACTION committed<br/>";
} else {
    $message = "-------\n";
    $message .= $exp . "\n";
    $message .= "Error sending " . $exp;
    $message .= "-------" . "\n";
}

echo $message;


$date = date_create();
date_timestamp_get($date);
/*$sql_token = ("insert into countex (name, usagex, timestamp) values ('Event-Catch', '" . $id . " events synced', '" . date_timestamp_get($date) ."');");
//echo $sql_token . "\n";
if (mysqli_query($dbAdapter, $sql_token)) {
//echo "Export documented\n";
} else {
//echo "Error documenting" . mysqli_error($dbAdapter) . "\n";
}
 */

$sql_admin = ('insert into logbook (job, message, full) values ("eventCatch", "' . $id . ' events synced", "' . $events . '")');
mysqli_query($dbAdapter, $sql_admin);


mysqli_close($dbNav);
mysqli_close($dbAdapter);

////////////
function storeAction($dbAdapter, $memberid, $value)
{

    global $actions;
    //echo sizeof($actions);

    if (!in_array($memberid . $value, $actions)) {

        //echo "push " . $memberid . $value;
        array_push($actions, $memberid . $value);

        //echo "<<<<<<<<< STORE";
        mysqli_query($dbAdapter, "SET NAMES 'utf8'");
        $exp = "insert into baaction (memberid, action) values ('" . $memberid . "', '" . $value . "') ";
        //echo $exp . "\n";
        if (mysqli_query($dbAdapter, $exp)) {
        } else {
            $message = "-------\n";
            $message .= $exp . "\n";
            $message .= "Error sending " . $exp;
            $message .= "-------" . "\n";
        }
    } else {
        echo "decline";
    }
    //echo $message . "\n";
}

function getUmlauteArray()
{
    return array('Ã¼' => 'ü', 'Ã¤' => 'ä', 'Ã¶' => 'ö', 'Ã–' => 'Ö', 'ÃŸ' => 'ß', 'Ãœ' => 'Ü');
}

function fixeUmlaute($message)
{
    //echo $message;
    $umlaute = getUmlauteArray();
    foreach ($umlaute as $key => $value) {
        $message = str_replace($key, $value, $message);
    }
    return $message;
}
