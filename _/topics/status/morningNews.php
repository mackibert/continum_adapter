<?php

ini_set('display_errors', '1');
error_reporting(E_ALL);

// Environment
$env = "live";

// Basis-Includes
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
include $project_root .	'helper/dbNav.php';
include $project_root .	'helper/mailfunctions.php';

$absender   = "server@objectix.de";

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
    if($httpcode>=200 && $httpcode<303){
        return "+";
    } else {
        
        $sender = "server@objectix.de";
        $sender_email = "server@objectix.de";
        $reply_email = "server@objectix.de";
        $dateien = "";
        mailTo($absender, $url . " instable?", $url . " liefert Statuscode " . $httpcode, $message);

        return $httpcode;
    }
}  


/////////
// PROG
/////////

  $hddcolor="white";

  try {
	$diskStatus = new DiskStatus('/');
  
	$freeSpace = $diskStatus->freeSpace();
	$totalSpace = $diskStatus->totalSpace();
	$barWidth = ($diskStatus->usedSpace()/100) * 400;
  
      try {
          $free = round((100 - ($diskStatus->freeSpace(DiskStatus::RAW_OUTPUT) / $diskStatus->totalSpace(DiskStatus::RAW_OUTPUT)) * 100), 1);
      } catch (Exception $e) {
        throw $e;
      }
      
      if ($free < 90) {
          $hddcolor="green";
      } else if ($free < 93) {
          $hddcolor="orange";
      } else if ($free < 99) {
          $hddcolor="red";
      } else {
          $hddcolor="purple";
      }
      
  } catch (Exception $e) {
	// echo 'Error ('.$e->getMessage().')';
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

/////////////////////////////////////////////////////////////

    $message = "<b>SubSystems Status</b><br/><br/>";
    $people_json = file_get_contents('current_state.json');
    $decoded_json = json_decode($people_json, false);
    
    $message .= "<table>";

    $message .= "<tr>";

    $message .= "<td width=20% bgcolor=#f9f9f9>now</td><td colspan=2 width=20% bgcolor=" . $hddcolor . ">&nbsp;</td><td width=40%> HDD</td>";

    $message .= "</tr>";

    foreach ($decoded_json->reports as $row) {
    
        $message .= "<tr>";

        $message .= "<td width=20% bgcolor=#f9f9f9>" . $row->data->age . "</td><td width=10% bgcolor=" . $row->data->jobstatus . ">&nbsp;</td><td width=10% bgcolor=" . $row->data->jobrunstatus . ">&nbsp;</td><td width=40%> <a href='https://adapter.herzstiftung.de/json/readx.php?branch=" . $row->report ."'>" . $row->report . "</a></td>";

        $message .= "</tr>";
      
    }

    $message .= "<td><h3>Overall:</h3> </td><td></td><td><h3>" . $decoded_json->status . "</h3></td>";
    $message .= "</tr>";

    $message .= "</table><br/><hr/><br/>";

/////////////////////////////////////////////////////////////


  $message .= "<b>Disk Status</b><br/><br/>";
  $message .= "Free: " . $freeSpace . " (of  " . $totalSpace . ")  " . $diskStatus->usedSpace() . "%<br/><hr/><br/>";

  $message .= "<b>Mem Status</b><br/><br/>";
  $message .= "Total:      " . $total . "<br/>";
  $message .= "Free:       " . $free . "<br/>";
  $message .= "Available:  " . $avail . "<br/><hr/><br/>";

  $message .= "<img src='https://adapter.herzstiftung.de/vnstat.png'><hr/><br/>";

  $message .= "<b>Apache Status</b><br/><br/>";
  $message .= "DHS:     " . urlExists("https://www.herzstiftung.de") . "<br/>";
  $message .= "Events:  " . urlExists("https://www.herzstiftung.de/service-und-aktuelles/herztermine-und-veranstaltungen") . "<br/>";
  $message .= "Shop:    " . urlExists("https://www.herzstiftung.de/bestellung") . "<br/>";
  $message .= "Check:   " . urlExists("https://www.herzstiftung.de/bestellung") . "<br/>";
  $message .= "XCheck:   " . urlExists("https://www.herxxzstiftung.de/bestellung") . "<br/>";
  $message .= "<br><hr/><br/>";
  
  $message .= "<b>Sync Status</b><br/><br/>";
  $message .= $statusRows . "<br/>";
  $message .= "<hr>Workflow: /status.php erstellt json";

/////////////////////////////////////////////////////////////

  $message .= "<b>Order-Problems</b><br/><br/>";
  $start = 0;

  

  //$sqlStatusOrder = ("select identifikation, email, timestamp from z2 where timestamp>(now()-(864000)) group by identifikation, email order by timestamp desc");
  $sqlStatusOrder = ("select identifikation, email, timestamp from z2 where timestamp>'2024-01-25' group by identifikation, email order by timestamp desc");
  $resultOrder = $dbAdapter->query($sqlStatusOrder);

  $last_email = "";
  $last_identifikation = "";
  $last_timestamp = 0;
  $color = "";

  $message .= "<table>";
  foreach ($resultOrder as $row) {
      
    if ($start>0) {
      
      //// echo $row['identifikation'] . " " . $row['timestamp'] . " " . $row['email']. "\n"; 
      if ($last_email == $row['email']) {

        // echo $last_identifikation . " " . $row['identifikation'] . "\n";
        if ($last_identifikation != $row['identifikation']) {
          
          // echo (double)strtotime($last_timestamp) . " " . (double)strtotime($row['timestamp']) . "\n";
          $diff = (double)strtotime($last_timestamp) - (double)strtotime($row['timestamp']);
          // echo $row['email'] . " " . $diff . "\n";
          if ($diff>7200) {
              $color = "green";
          } else if ($diff>120) {
              $color = "yellow";
          } else if ($diff>20) {
              $color = "orange";
          } else if ($diff>=0) {
            $color = "red";
          }
          // echo $row['timestamp'] . " " . $last_timestamp . "     ";
          $message .= "<tr>";
          $message .= "<td width=10% bgcolor=" . $color . ">&nbsp;</td><td width=30%>" . $row['identifikation'] . " > " . $last_identifikation . "</td><td>" . $row['email'] . "</td><td>" . convertTime($diff) . "</td>";
          $message .= "</tr>";
        
        } else {
          
          $diff = (double)strtotime($last_timestamp) - (double)strtotime($row['timestamp']);
          // echo $row['email'] . " " . $diff . "\n";
          if ($diff>7200) {
              $color = "green";
          } else if ($diff>120) {
              $color = "yellow";
          } else if ($diff>20) {
              $color = "orange";
          } else if ($diff>=0) {
            $color = "red";
          }
          // echo $row['timestamp'] . " " . $last_timestamp . "     ";
          $message .= "<tr>";
          $message .= "<td width=10% bgcolor=" . $color . ">&nbsp;</td><td width=30%>" . $row['identifikation'] . " > " . $last_identifikation . "</td><td>" . $row['email'] . "</td><td>" . convertTime($diff) . "</td>";
          $message .= "</tr>";
        }
      }
    }
    $start++;

    $last_email = $row['email'];
    $last_identifikation = $row['identifikation'];
    $last_timestamp = $row['timestamp'];
  }
  $message .= "</table><br/><hr/><br/>";

/////////////////////////////////////////////////////////////

  mailTo($absender, "SERVER-STATUS " . $decoded_json->status . " with " . $diskStatus->usedSpace() . "%", $message);


function convertTime($dec) {
    
    $seconds = $dec % 60;
    
    $minutes = floor($dec / 60);

    return lz($minutes)."m ".lz($seconds) . "s";
}

// lz = leading zero
function lz($num)
{
    return (strlen($num) < 2) ? "0{$num}" : $num;
}
?>
