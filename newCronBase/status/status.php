<?php

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Environment
$env = "live";

// Basis-Includes
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
include $project_root .	'helper/dbNav.php';
require_once '/data/app/vhosts/adapter/mailservice/mailerLib.php';

$debug = 0; 

$absender   = "server@objectix.de";

// Status-Zeilen lesen
/*
$dbNav = mysqli_connect("vwp3955.webpack.hosteurope.de", "db1015006-z2wei", "33!%Xzk2lRtZUA43", "db1015006-2");
mysqli_query($dbNav, "SET NAMES 'utf8'");
if(!$dbNav) {
  exit("Verbindungsfehler: ".mysqli_connect_error());
}
*/
$sqlStatusRead = ("SELECT * FROM status");
$resultStatus = $dbNav->query($sqlStatusRead);
$navs = $resultStatus->num_rows;

$statusRows = "";
foreach ($resultStatus as $row) { 
    $statusRows .=  $row['timestamp'] . " " . $row['topic'] . ": " . $row['comment'] . "<br/>";
}
mysqli_close($dbNav);
// /Status-Zeilen lesen


/**
 * Disk Status Class
 *
 * http://pmav.eu/stuff/php-disk-status/
 *
 * v1.0 - 17/Oct/2008
 * v1.1 - 22/Ago/2009 (Exceptions added.)
 */

class DiskStatus {

	const RAW_OUTPUT = true;
  
	private $diskPath;
  
  
	function __construct($diskPath) {
	  $this->diskPath = $diskPath;
	}
  
  
	public function totalSpace($rawOutput = false) {
	  $diskTotalSpace = @disk_total_space($this->diskPath);
  
	  if ($diskTotalSpace === FALSE) {
		throw new Exception('totalSpace(): Invalid disk path.');
	  }
  
	  return $rawOutput ? $diskTotalSpace : $this->addUnits($diskTotalSpace);
	}
  
  
	public function freeSpace($rawOutput = false) {
	  $diskFreeSpace = @disk_free_space($this->diskPath);
  
	  if ($diskFreeSpace === FALSE) {
		throw new Exception('freeSpace(): Invalid disk path.');
	  }
  
	  return $rawOutput ? $diskFreeSpace : $this->addUnits($diskFreeSpace);
	}
  
  
	public function usedSpace($precision = 1) {
	  try {
		return round((100 - ($this->freeSpace(self::RAW_OUTPUT) / $this->totalSpace(self::RAW_OUTPUT)) * 100), $precision);
	  } catch (Exception $e) {
		throw $e;
	  }
	}
  
  
	public function getDiskPath() {
	  return $this->diskPath;
	}
  
  
	private function addUnits($bytes) {
	  $units = array( 'B', 'KB', 'MB', 'GB', 'TB' );
  
	  for($i = 0; $bytes >= 1024 && $i < count($units) - 1; $i++ ) {
		$bytes /= 1024;
	  }
  
	  return round($bytes, 1).' '.$units[$i];
	}
  
  }

  function urlExists($url=NULL)  
{  
    if($url == NULL) return false;  
    $ch = curl_init($url);  
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);  
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);  
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);  
    $data = curl_exec($ch);  
    $httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE);  
    curl_close($ch);  
    if($httpcode>=200 && $httpcode<300){  
        return true;  
    } else {  
        return false;  
    }  
}  


function __mail_att($subject, $message, $sender, $sender_email, $reply_email, $dateien)
{
    $mail = new PHPMailer(true);

    try {

        $mail->isSMTP();                                            // Send using SMTP
        $mail->Host       = 'smtp.ionos.de';                    // Set the SMTP server to send through
        $mail->SMTPAuth   = true;
        $mail->Username   = 'info@dhs-frankfurt.de';                     // SMTP username
        $mail->Password   = 'pyqde3-gYtzon-zohtig';                               // SMTP password
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;         // Enable TLS encryption; `PHPMailer::ENCRYPTION_SMTPS` encouraged
        $mail->Port       = 587;                                    // TCP port to connect to, use 465 for `PHPMailer::ENCRYPTION_SMTPS` above

        //Recipients
        $mail->setFrom('server@objectix.de', 'OSS');
        $mail->addReplyTo('server@objectix.de', 'OSS Servermgmt');

        // Content
        $mail->isHTML(true);                                  // Set email format to HTML
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        // SENDING
        $mail->addAddress('schramm@objectix.de', 'DHS');     // Add a recipient
        $mail->send();

        echo '.';
    } catch (Exception $e) {
        echo "Message could not be sent. Mailer Error: {$mail->ErrorInfo}";
    }
}

/////////
// PROG
/////////
  
  echo "[INFO] Skript gestartet.\n";
  
  try {
	$diskStatus = new DiskStatus('/');
  
	$freeSpace = $diskStatus->freeSpace();
	$totalSpace = $diskStatus->totalSpace();
	$barWidth = ($diskStatus->usedSpace()/100) * 400;
  
  } catch (Exception $e) {
	echo 'Error ('.$e->getMessage().')';
	exit();
  }
  
  $fh = fopen('/proc/meminfo','r');
  $mem = 0;
  while ($line = fgets($fh)) {
    $pieces = array();
    if (preg_match('/^MemTotal:\s+(\d+)\skB$/', $line, $pieces)) {
		$mem = $pieces[1];
		$total = "$mem kB RAM found";
    } elseif (preg_match('/^MemFree:\s+(\d+)\skB$/', $line, $pieces)) {
		$mem = $pieces[1];
		$free = "$mem kB RAM found";
    } elseif (preg_match('/^MemAvailable:\s+(\d+)\skB$/', $line, $pieces)) {
		$mem = $pieces[1];
		$avail = "$mem kB RAM found";
    } 
  }
  fclose($fh);

  echo "[INFO] Environment: {$env}\n";
  echo "[INFO] Status-Zeilen werden aus der Datenbank gelesen...\n";
  echo "[INFO] Status-Zeilen erfolgreich gelesen: {$navs} Einträge.\n";
  echo "[INFO] DiskStatus-Objekt wird erstellt...\n";
  echo "[INFO] Disk- und Speicherstatus werden ermittelt...\n";
  echo "[INFO] Speicherinformationen aus /proc/meminfo gelesen.\n";
  
  $message = "<b>Disk Status</b><br/><br/>";
  $message .= "Free: " . $freeSpace . " (of  " . $totalSpace . ")  " . $diskStatus->usedSpace() . "%<br/><hr/><br/>";

  $message .= "<b>Mem Status</b><br/><br/>";
  $message .= "Total:      " . $total . "<br/>";
  $message .= "Free:       " . $free . "<br/>";
  $message .= "Available:  " . $avail . "<br/><hr/><br/>";

  $message .= "<b>Apache Status</b><br/><br/>";
  $message .= "DHS:     " . urlExists("https://www.herzstiftung.de") . "<br/>";
  $message .= "Events:  " . urlExists("https://www.herzstiftung.de/service-und-aktuelles/herztermine-und-veranstaltungen") . "<br/>";
  $message .= "Shop:    " . urlExists("https://www.herzstiftung.de/bestellung") . "<br/>";
  $message .= "Check:   " . urlExists("https://www.herzstiftung.de/bestellung") . "<br/>";
  $message .= "<br><hr/><br/>";

  $message .= "<b>Sync Status</b><br/><br/>";
  $message .= $statusRows . "<br/>";
  
  echo "[INFO] Status-Mail wird vorbereitet...\n";
  $sql_admin = ("insert into logbook (job, message, full) values ('status', '" . $message . "', '')");
  echo "[INFO] Logging in logbook...\n";
  mysqli_query($dbAdapter, $sql_admin);
  mysqli_close($dbAdapter);
  echo "[INFO] Datenbankverbindung geschlossen.\n";
  
  //mail_mail("dhs@objectix.de", '', "SERVER-STATUS", $message, 'info@herzstiftung.de', 'info@herzstiftung.de', 'info@herzstiftung.de', [], 1 );
  //echo "[INFO] Status-Mail wird versendet...\n";
  //echo "[INFO] Skript abgeschlossen.\n";
  ?>
  
  
Disk Status
------------

Free:      <?= $freeSpace ?> (of <?= $totalSpace ?>) <?= $diskStatus->usedSpace() ?>%

Mem Status
------------

Total:     <?= $total ?>

Free:      <?= $free ?>

Available: <?= $avail ?>


Apache Status
-------------

DHS:    <?= urlExists("https://www.herzstiftung.de"); ?>

Events: <?= urlExists("https://www.herzstiftung.de/service-und-aktuelles/herztermine-und-veranstaltungen"); ?>

Shop:   <?= urlExists("https://www.herzstiftung.de/bestellung"); ?>

Check:  <?= urlExists("https://www.herzstixxxftung.de/bestellung"); ?>

------------

/data/app/vhosts/adapter/_/topics/status/status.php

<?php
/*
  $dbAdapter = mysqli_connect("localhost", "root", "dhs1234", "DHSADAPTER_TEST");
  mysqli_query($dbAdapter, "SET NAMES 'utf8'");
  if(!$dbAdapter) {
    exit("Verbindungsfehler: ".mysqli_connect_error());
  }
    */
  

//mail_att("SERVER-STATUS", $message, $absender, $absender, $absender, "");

?>
