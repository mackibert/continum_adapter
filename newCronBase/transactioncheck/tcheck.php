<?php
// Environment
$env = "live";

// Basis-Includes
require_once __DIR__ . '/../env_loader.php';
include '/data/app/paths.php';
include $project_root .	'helper/dbAdapter.php';
include $project_root .	'helper/mailfunctions.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception;

require '/data/app/vhosts/adapter/mailservice/phpmailer/Exception.php';
require '/data/app/vhosts/adapter/mailservice/phpmailer/PHPMailer.php';
require '/data/app/vhosts/adapter/mailservice/phpmailer/SMTP.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Debug: 0 = Produktion, 1 = Dry-Run (Mail nur an DEBUG_MAIL)
$debug = dhsDebug();

if ($debug) {
    $email = dhsCfg('DEBUG_MAIL');
    $hint  = "-DEBUG";
} else {
    $email = "webseite@herzstiftung.de";
    $hint  = "";
}

class Domain
{
    // property declaration
    public $url       = '';
    public $ipv4      = '';
    public $ipv6      = '';
    public $checkmode = '';

}

$result = CallAPI("GET", "http://adapter-neu.herzstiftung.de:8082/users/frb/transactions");
$result = str_replace("\"", "", $result);
$result = str_replace("[", "", $result);
$result = str_replace("]", "", $result);

$frbs = explode(",", ($result));

$res = [];
$s[] = [];
$m   = 0;
$r   = 0;

$counter = 0;
$daten   = [];

$target = date("Y-m-d", time() - 86400);

foreach ($frbs as $frb) {

    $data = explode("::", ($frb));

    $tid  = $data[0];
    $date = $data[1];

    if (in_array($date, $daten) == false) {
        array_push($daten, $date);
        ${"d" . $date} = $date;
        ${"s" . $date} = 0;
        ${"m" . $date} = 0;
        ${"r" . $date} = 0;
        ${"t" . $date} = "";

    }

    if (strpos($tid, "_recur") > 0) {
        ${"r" . $date}++;
    } else {
        $sql    = ("SELECT * FROM frbobject where transaction_id='" . $tid . "'");
        $result = $dbAdapter->query($sql);

        ${"t" . $date} .= $tid . " ";

        if (mysqli_num_rows($result) > 0) {
            ${"s" . $date}++;
        } else {
            //echo "*" . $tid . " >" . mysqli_num_rows($result) . "*\n";
            ${"m" . $date}++;
        }
    }

    /*
    if ($last_date != $date) {

		if ($counter>0) {
			echo $date;
			echo "\n--------------\n";

			echo "Success: " . $s . "\n";
			echo "Failure: " . $m . "\n";
			echo "Recurr.: " . $r . "\n";
			echo "--------------\n\n";

			$s = 0;
			$m = 0;
			$r = 0;
		}
		$counter++;
    }
	*/

    try {
        $diskStatus = new DiskStatus('/');

        $freeSpace  = $diskStatus->freeSpace();
        $totalSpace = $diskStatus->totalSpace();
        $barWidth   = ($diskStatus->usedSpace() / 100) * 400;

    } catch (Exception $e) {
        echo 'Error (' . $e->getMessage() . ')';
        exit();
    }

    $fh  = fopen('/proc/meminfo', 'r');
    $mem = 0;
    while ($line = fgets($fh)) {
        $pieces = [];
        if (preg_match('/^MemTotal:\s+(\d+)\skB$/', $line, $pieces)) {
            $mem   = $pieces[1];
            $total = "$mem kB RAM found";
        } elseif (preg_match('/^MemFree:\s+(\d+)\skB$/', $line, $pieces)) {
            $mem  = $pieces[1];
            $free = "$mem kB RAM found";
        } elseif (preg_match('/^MemAvailable:\s+(\d+)\skB$/', $line, $pieces)) {
            $mem   = $pieces[1];
            $avail = "$mem kB RAM found";
        }
    }
    fclose($fh);

    $message_html = "<h2>Serverstatus</h2>";

    $message_html .= "<b>Disk Status</b><br/><br/>";
    $message_html .= "Free: " . $freeSpace . " (of  " . $totalSpace . ")  <font size='3'><b>Belegt:" . $diskStatus->usedSpace() . "%</b></font><br/><hr/><br/>";

    $message_html .= "<b>Mem Status</b><br/><br/>";
    $message_html .= "Total:      " . $total . "<br/>";
    $message_html .= "Free:       " . $free . "<br/>";
    $message_html .= "Available:  " . $avail . "<br/><hr/><br/>";

}

$message_html = "<h2>Transaktionsabgleich FRB - Adapter</h2>";

$start = 1;
$end   = 3;

if (isset($_GET['ALL'])) {
    $start = 0;
    $end   = 5;
}

for ($x = $start; $x < $end; $x++) {
    if ($daten[$x] == $target) {

        $d = "d" . $daten[$x];
        $s = "s" . $daten[$x];
        $m = "m" . $daten[$x];
        $r = "r" . $daten[$x];
        $message_html .= "" . $$d . "<br/>";
        $message_html .= "<br/>--------------<br/>";

        $message_html .= "Success: " . $$s / 2 . "<br/>";
        $message_html .= "Failure: " . $$m / 2 . "<br/>";
        $message_html .= "Recurr.: " . $$r / 2 . "<br/>";
        $message_html .= "--------------<br/><br/>";

    }

}

$message_html .= "--------------------------\n" . date("d.M.Y") . "\n";

$message_html = str_replace("\n", "<br>", $message_html);

mailTo($email, "T-CHECK " . $hint, $message_html);

function CallAPI($method, $url, $data = false)
{
    $curl = curl_init();

    switch ($method) {
        case "POST":
            curl_setopt($curl, CURLOPT_POST, 1);

            if ($data) {
                curl_setopt($curl, CURLOPT_POSTFIELDS, $data);
            }

            break;
        case "PUT":
            curl_setopt($curl, CURLOPT_PUT, 1);
            break;
        default:
            if ($data) {
                $url = sprintf("%s?%s", $url, http_build_query($data));
            }

    }

    // Optional Authentication:
    curl_setopt($curl, CURLOPT_HTTPAUTH, CURLAUTH_BASIC);
    curl_setopt($curl, CURLOPT_USERPWD, "username:password");

    curl_setopt($curl, CURLOPT_URL, $url);
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, 1);

    $result = curl_exec($curl);

    curl_close($curl);

    return $result;
}

/**
 * Disk Status Class
 *
 * http://pmav.eu/stuff/php-disk-status/
 *
 * v1.0 - 17/Oct/2008
 * v1.1 - 22/Ago/2009 (Exceptions added.)
 */

class DiskStatus
{

    const RAW_OUTPUT = true;

    private $diskPath;

    public function __construct($diskPath)
    {
        $this->diskPath = $diskPath;
    }

    public function totalSpace($rawOutput = false)
    {
        $diskTotalSpace = @disk_total_space($this->diskPath);

        if ($diskTotalSpace === false) {
            throw new Exception('totalSpace(): Invalid disk path.');
        }

        return $rawOutput ? $diskTotalSpace : $this->addUnits($diskTotalSpace);
    }

    public function freeSpace($rawOutput = false)
    {
        $diskFreeSpace = @disk_free_space($this->diskPath);

        if ($diskFreeSpace === false) {
            throw new Exception('freeSpace(): Invalid disk path.');
        }

        return $rawOutput ? $diskFreeSpace : $this->addUnits($diskFreeSpace);
    }

    public function usedSpace($precision = 1)
    {
        try {
            return round((100 - ($this->freeSpace(self::RAW_OUTPUT) / $this->totalSpace(self::RAW_OUTPUT)) * 100), $precision);
        } catch (Exception $e) {
            throw $e;
        }
    }

    public function getDiskPath()
    {
        return $this->diskPath;
    }

    private function addUnits($bytes)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        for ($i = 0; $bytes >= 1024 && $i < count($units) - 1; $i++) {
            $bytes /= 1024;
        }

        return round($bytes, 1) . ' ' . $units[$i];
    }

}
