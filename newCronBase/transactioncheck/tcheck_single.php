<?php
include '/home/adapter/crons/connect.php';

require '/home/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/home/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

$debug = false;
$email = "schramm@objectix.de";

class Domain
{
    // property declaration
    public $url       = '';
    public $ipv4      = '';
    public $ipv6      = '';
    public $checkmode = '';

}

$result = CallAPI("GET", "https://api.fundraisingbox.com/v1/transactions.json?criteria[token]=vv70dgopmf0kb31x4j4hqm2wtn4b4ophzuvljw93odrip7y686crwj59ob3bijct");
echo $result;

//$jsons = JSON::parse($result);

/*$result = str_replace("\"", "", $result);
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

    echo $frb . "\n";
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

    echo $tid . "\n";

}

/*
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
*/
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

$message_html = "<h2>Transaktionsabruf FRB -> Adapter</h2>";

$message_html .= "--------------------------\n" . date("d.M.Y") . "\n";

$message_html = str_replace("\n", "<br>", $message_html);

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
