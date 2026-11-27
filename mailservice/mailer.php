<?php

declare(strict_types=1);

// Basis-Includes
include '/data/app/paths.php';
include $project_root . 'helper/dbAdapter.php';
//include $project_root . 'helper/dbNav.php';

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

/**
 * Die Antwort auf DATA vor RSET/QUIT sichern. getLastReply() nach send()
 * kann bereits die Antwort auf den Verbindungsabbau enthalten.
 */
class MailerDiagnosticSMTP extends SMTP
{
    public $lastDataResponse = '';

    public function data($msg_data)
    {
        $this->lastDataResponse = '';
        $accepted = parent::data($msg_data);
        $this->lastDataResponse = $this->getLastReply();
        return $accepted;
    }
}


$output = '';
http_response_code(200);

// .env in Prozessumgebung laden (falls noch nicht durch den Webserver gesetzt)
// Zentrale Mail-/SMTP-Konfiguration (Single Source of Truth):
$envFile = '/data/app/vhosts/adapter/config/mail.env';
if (file_exists($envFile)) {
    $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }
        $key = trim(substr($line, 0, $eqPos));
        $val = trim(substr($line, $eqPos + 1));
        // Nur setzen wenn nicht bereits von außen gesetzt (z.B. Apache SetEnv)
        if (getenv($key) === false) {
            putenv("$key=$val");
        }
    }
}

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        error_log('mailer.php FATAL: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        http_response_code(500);
        echo "\nMail processing failed *nl* ";
    }
});

function envRequired(string $key): string
{
    $value = getenv($key);
    if ($value === false || trim($value) === '') {
        error_log("mailer.php: Missing required environment variable '$key'");
        http_response_code(500);
        echo 'Missing SMTP configuration: ' . $key;
        exit;
    }
    return trim($value);
}

$mailhost     = envRequired('SMTP_DHS_HOST');
$mailuser     = envRequired('SMTP_DHS_USER');
$mailpassword = envRequired('SMTP_DHS_PASSWORD');
$mailsendfrom = envRequired('SMTP_DHS_FROM');

$mailhost_DSHF     = envRequired('SMTP_DSHF_HOST');
$mailuser_DSHF     = envRequired('SMTP_DSHF_USER');
$mailpassword_DSHF = envRequired('SMTP_DSHF_PASSWORD');
$mailsendfrom_DSHF = envRequired('SMTP_DSHF_FROM');

if (isset($_SERVER['HTTP_ORIGIN'])) {
    header('Access-Control-Allow-Origin: ' . $_SERVER['HTTP_ORIGIN']);
    header('Access-Control-Allow-Credentials: true');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    header('Access-Control-Max-Age: 86400');

    if (isset($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'])) {
        header('Access-Control-Allow-Headers: ' . $_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS']);
    } else {
        header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
    }

    error_log('mailer.php ORIGIN: ' . $_SERVER['HTTP_ORIGIN']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    echo "OK *nl*";
    exit;
}

$debug = isset($_GET['debug']) ? 1 : 0;

$output .= "############ *nl* ";
$output .= "\ndebug: " . $debug . " *nl* ";
$output .= "\n############ *nl* ";

$attributes = ['mailtext', 'empfaenger', 'subject'];

if ($debug === 0) {
    $output .= "\nGetting data from POST *nl* ";
    foreach ($attributes as $attribute) {
        if (!isset($_POST[$attribute]) || trim((string) $_POST[$attribute]) === '') {
            $output .= "\nMissing " . $attribute . " *nl* ";
            error_log("mailer.php: Missing POST attribute '$attribute'");
            http_response_code(400);
            echo $output;
            exit;
        }
    }
    $output .= "\nData got *nl* ";
} else {
    $output .= "\nSetting data for Testmail *nl* ";
    $_POST['empfaenger'] = 'dhs@objectix.de';
    $_POST['subject']    = 'testnachricht';
    $_POST['mailtext']   = 'TEST-BODY';
}

$output .= "\n####Before fraud check######## *nl* ";

$mailtext   = (string) $_POST['mailtext'];
$empfaenger = trim((string) $_POST['empfaenger']);
$subject    = trim((string) $_POST['subject']);

$output .= "\nempfaenger: " . $empfaenger . " *nl* ";
$output .= "\nsubject: " . $subject . " *nl* ";
$output .= "\nmailtext: ---shortened--- *nl* ";
$output .= "\n############ *nl* ";

$checksum = hash('sha256', $empfaenger . $subject . $mailtext);

appendLog('/data/app/vhosts/adapter/_/logs/mail.log', './vhosts/adapter/mailservice/mailer.php  ->' . $empfaenger . PHP_EOL);

$skipFraudSubjects = [
    'Ihre Kennwort-Anfrage',
    'Ihr Sprechstundeneintrag wurde übermittelt!',
    'Ihr Registrierungslink',
];

// WICHTIGER FIX: strpos() kann false oder 0 liefern. "< 0" ist falsch.
$isTagesreport = strpos($subject, 'Tagesreport') !== false;

if (!$isTagesreport && !in_array($subject, $skipFraudSubjects, true)) {
    $sql_age = "SELECT checksum, timestamp FROM mailer " .
        "WHERE subject NOT IN ('Ihre Kennwort-Anfrage', 'Ihr Sprechstundeneintrag wurde übermittelt!', 'Ihr Registrierungslink') " .
        "ORDER BY timestamp DESC LIMIT 1";

    $result = $dbAdapter->query($sql_age);
    if ($result !== false) {
        $obj = $result->fetch_object();
        $lastChecksum = ($obj !== null) ? (string) ($obj->checksum ?? '') : '';
        $output .= "\nlast checksum is " . $lastChecksum . " *nl* ";
        if ($lastChecksum !== '' && hash_equals($lastChecksum, $checksum)) {
            $lastTimestamp = (string) ($obj->timestamp ?? '');
            $output .= "\nFRAUD direct duplicate " . $lastTimestamp . " *nl* ";
            $mailtext   = 'Mail to ' . $empfaenger . ' ... ' . $subject;
            $empfaenger = 'fraud@objectix.de';
            $subject    = 'Multi-Email-Sendout detected';
            $_POST['mailtext']   = $mailtext;
            $_POST['empfaenger'] = $empfaenger;
            $_POST['subject']    = $subject;
            $checksum = hash('sha256', $empfaenger . $subject . $mailtext . microtime(true));
        }
    } else {
        error_log('mailer.php: Fraud query failed: ' . mysqli_error($dbAdapter));
    }
}

$absender = 'info@herzstiftung.de';
$origin   = (strpos($mailtext, 'Herzforschung') !== false) ? 'DSHF' : 'DHS';

$output .= "\n* start sending *nl* ";

$uuidv4 = guidv4();
$archivePath = '/data/app/vhosts/adapter/mailservice/correspondence/' . $uuidv4 . '.html';

if (file_put_contents($archivePath, $mailtext) === false) {
    error_log('mailer.php: Could not write archive file: ' . $archivePath);
} else {
    $output .= "\n* archived to /data/app/vhosts/adapter/mailservice/correspondence/$uuidv4.html *nl* ";
}

$link = 'https://adapter-neu.herzstiftung.de/correspondence/' . $uuidv4 . '.html';

$bcc        = isset($_POST['bcc']) ? trim((string) $_POST['bcc']) : '';
$sendername = 'Deutsche Herzstiftung e.V.';

// Absender/Anzeigename passend zur Herkunft (fürs Dashboard-Logging).
$fromEmailLog = ($origin === 'DSHF') ? $mailsendfrom_DSHF : $mailsendfrom;
$fromNameLog  = ($origin === 'DSHF') ? 'Deutsche Stiftung für Herzforschung' : $sendername;

$empfaengerEsc = mysqli_real_escape_string($dbAdapter, $empfaenger);
$subjectEsc    = mysqli_real_escape_string($dbAdapter, $subject);
$linkEsc       = mysqli_real_escape_string($dbAdapter, $link);
$checksumEsc   = mysqli_real_escape_string($dbAdapter, $checksum);
$absenderEsc   = mysqli_real_escape_string($dbAdapter, $fromEmailLog);
$sendernameEsc = mysqli_real_escape_string($dbAdapter, $fromNameLog);
$originEsc     = mysqli_real_escape_string($dbAdapter, $origin);
$bccEsc        = mysqli_real_escape_string($dbAdapter, $bcc);

// Rich-Logging fürs Dashboard: Herkunft/Absender/Empfänger direkt mitschreiben.
$sql_mailer = "INSERT IGNORE INTO mailer (address, subject, content, checksum, source, origin, from_email, from_name, bcc, status) " .
    "VALUES ('$empfaengerEsc', '$subjectEsc', '$linkEsc', '$checksumEsc', 'website:mailer', '$originEsc', '$absenderEsc', '$sendernameEsc', '$bccEsc', 'queued')";

if (!mysqli_query($dbAdapter, $sql_mailer)) {
    error_log('mailer.php: INSERT mailer failed: ' . mysqli_error($dbAdapter));
}

$output .= "\nprepared: " . $empfaenger . ' ' . $bcc . ' ' . $subject . " *nl* ";

$accepted = mail_att($empfaenger, $bcc, $subject, $mailtext, $absender, $absender, $absender, '', $debug, $sendername, $checksum);
$output .= $accepted
    ? "\nMail accepted by SMTP server (delivery not confirmed) *nl* "
    : "\nMail not accepted for sending *nl* ";

http_response_code($accepted ? 200 : 502);
echo $output;


function mail_att($to, $bcc, $subject, $message, $sender, $sender_email, $reply_email, $dateien, $debug, $sendername, $checksum = ''): bool
{
    global $output, $dbAdapter, $origin;
    global $mailhost, $mailuser, $mailpassword, $mailsendfrom;
    global $mailhost_DSHF, $mailuser_DSHF, $mailpassword_DSHF, $mailsendfrom_DSHF;

    $mail = new PHPMailer(true);
    $smtp = new MailerDiagnosticSMTP();
    $mail->setSMTPInstance($smtp);
    $attemptId = guidv4();
    $startedAt = (new \DateTimeImmutable())->format('c');
    $sendT0 = microtime(true);
    $lastServerResponse = '';

    // Temporär standardmäßig aktiv; mit SMTP_DIAGNOSTICS=0 abschalten.
    // Optional auf einen Empfänger begrenzen, ohne Empfänger zu verändern.
    $diagnosticSetting = getenv('SMTP_DIAGNOSTICS');
    $diagnostics = $diagnosticSetting === false
        || in_array(strtolower(trim($diagnosticSetting)), ['1', 'true', 'yes', 'on'], true);
    $filter = trim((string) getenv('SMTP_DIAGNOSTICS_TO'));
    $actualTo = ((int) $debug === 1) ? 'schramm@objectix.de' : $to;
    $actualBcc = ((int) $debug === 1) ? '' : $bcc;
    if ($filter !== '') {
        $diagnostics = $diagnostics && (
            strcasecmp($actualTo, $filter) === 0
            || ($actualBcc !== '' && strcasecmp($actualBcc, $filter) === 0)
        );
    }

    $writeLog = static function (string $event, array $data = []) use ($attemptId, $diagnostics): void {
        if (!$diagnostics) {
            return;
        }
        $json = json_encode([
            'time' => (new \DateTimeImmutable())->format('c'),
            'attempt_id' => $attemptId,
            'event' => $event,
            'data' => $data,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        error_log('mailer.smtp ' . ($json === false ? '{"event":"log_encoding_failed"}' : $json));
    };

    // Nur Serverantworten erfassen. Client-Ausgaben können Passwörter,
    // AUTH-Nutzdaten, Mailtexte und Registrierungslinks enthalten.
    // Auch bei deaktiviertem Detail-Log bleibt die Antwortauswertung aktiv.
    $mail->SMTPDebug = SMTP::DEBUG_SERVER;
    $mail->Debugoutput = static function (string $str, int $level) use (&$lastServerResponse, $writeLog): void {
        $prefix = 'SERVER -> CLIENT:';
        if (strpos($str, $prefix) !== 0) {
            return;
        }
        $lastServerResponse = trim(substr($str, strlen($prefix)));
        $writeLog('smtp_server_response', ['response' => $lastServerResponse]);
    };

    try {
        $mail->isSMTP();
        $mail->SMTPAuth = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';

        if ($origin === 'DHS') {
            $mail->Host = $mailhost;
            $mail->Username = $mailuser;
            $mail->Password = $mailpassword;
            $mail->setFrom($mailsendfrom, 'Deutsche Herzstiftung e.V.');
            $mail->addReplyTo($mailsendfrom, '');
        } else {
            $mail->Host = $mailhost_DSHF;
            $mail->Username = $mailuser_DSHF;
            $mail->Password = $mailpassword_DSHF;
            $mail->setFrom($mailsendfrom_DSHF, 'Deutsche Stiftung für Herzforschung');
            $mail->addReplyTo($mailsendfrom_DSHF, '');
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = $message;
        $mail->AltBody = trim(strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", $message)));

        if ((int) $debug === 1) {
            $output .= "\n+++ debug send *nl* ";
            $mail->addAddress('schramm@objectix.de', 'DHS');
        } else {
            $output .= "\n+ send normally *nl* ";
            $mail->addAddress($to, 'herzstiftung.de');
            if ($bcc !== '') {
                $mail->addBcc($bcc, 'herzstiftung.de');
            }
        }

        // Bisherige Unterdrückung beibehalten, jedoch keinen Erfolg melden.
        if ($subject === 'Multi-Email-Sendout detected') {
            $writeLog('send_skipped', ['reason' => 'duplicate_detection']);
            $output .= "\nMail suppressed by duplicate detection *nl* ";
            if ($checksum !== '') {
                updateMailerResponse($dbAdapter, $checksum,
                    '# Attempt-ID: ' . $attemptId . "\nFEHLER: Versand durch Duplikatprüfung unterdrückt",
                    0, 'failed', 0);
            }
            return false;
        }

        $writeLog('send_start', [
            'smtp_host' => $mail->Host,
            'smtp_port' => $mail->Port,
            'phpmailer_version' => PHPMailer::VERSION,
            'from' => $mail->From,
            'envelope_from' => $mail->Sender !== '' ? $mail->Sender : $mail->From,
            'to' => $mail->getToAddresses(),
            'bcc' => $mail->getBccAddresses(),
            'subject' => $mail->Subject,
            'origin' => $origin,
        ]);

        $output .= "\n+ sending *nl* ";
        $sendT0 = microtime(true);
        $accepted = $mail->send();
        if (!$accepted) {
            throw new Exception($mail->ErrorInfo !== '' ? $mail->ErrorInfo : 'SMTP submission failed');
        }

        $elapsedMs = (int) round((microtime(true) - $sendT0) * 1000);
        $queueId = $smtp->getLastTransactionID();
        $dataResponse = trim($smtp->lastDataResponse);
        $smtpCode = smtpResponseCode($dataResponse);
        $messageId = trim($mail->getLastMessageID());
        $responseLine = $dataResponse !== ''
            ? $dataResponse
            : 'Keine DATA-Antwort erfasst; PHPMailer send() war erfolgreich';

        $writeLog('smtp_accepted', [
            'accepted_by_smtp' => true,
            'delivery_confirmed' => false,
            'message_id' => $messageId,
            'queue_id' => $queueId,
            'data_response' => $dataResponse,
            'elapsed_ms' => $elapsedMs,
        ]);

        $lines = [$actualTo . ': ' . $responseLine];
        if ($actualBcc !== '' && $actualBcc !== $actualTo) {
            $lines[] = $actualBcc . ': ' . $responseLine;
        }
        $lines[] = '# Attempt-ID: ' . $attemptId;
        $lines[] = '# Message-ID: ' . $messageId;
        $lines[] = '# Queue-ID: ' . (is_string($queueId) && $queueId !== '' ? $queueId : 'nicht ermittelt');
        $lines[] = '# Sent: ' . $startedAt;
        $lines[] = '# Host: ' . $mail->Host . ':' . $mail->Port . ' (' . strtoupper((string) $mail->SMTPSecure) . ')';
        $lines[] = '# From: ' . $mail->From;
        $lines[] = '# Envelope-From: ' . ($mail->Sender !== '' ? $mail->Sender : $mail->From);
        $lines[] = '# Origin: ' . $origin;
        $lines[] = '# Result: SMTP accepted; final delivery not confirmed';

        if ($checksum !== '') {
            updateMailerResponse($dbAdapter, $checksum, implode("\n", $lines), $elapsedMs, 'sent', $smtpCode);
        }

        // Keine internen SMTP-Details in die HTTP-Antwort schreiben.
        $output .= "\n+ accepted by SMTP server *nl* ";
        $output .= "\nAttempt-ID: " . $attemptId . " *nl* ";

        if ($subject === 'TEST BA MAILER') {
            mysqli_query($dbAdapter, "INSERT INTO logbook (job, message, full, color) VALUES ('mailer', 'Mailsystem OK', 'Accepted by SMTP server; delivery not confirmed', 'green')");
        }
        return true;
    } catch (Exception $e) {
        // PHPMailer kann nach einem RCPT-Fehler RSET senden. Die frühere
        // Fehlerantwort bleibt im fortlaufenden Detail-Log erhalten.
        $smtpError = $smtp->getError();
        $errorInfo = $mail->ErrorInfo !== '' ? $mail->ErrorInfo : $e->getMessage();
        $elapsedMs = (int) round((microtime(true) - $sendT0) * 1000);
        $smtpCode = isset($smtpError['smtp_code']) ? (int) $smtpError['smtp_code'] : 0;
        if ($smtpCode === 0 && $smtp->lastDataResponse !== '') {
            $smtpCode = smtpResponseCode($smtp->lastDataResponse);
        }
        // Keine erfolgreiche Cleanup-Antwort als Fehlercode speichern.
        if ($smtpCode < 400) {
            $smtpCode = 0;
        }

        $writeLog('send_failed', [
            'smtp_host' => $mail->Host,
            'from' => $mail->From,
            'envelope_from' => $mail->Sender !== '' ? $mail->Sender : $mail->From,
            'to' => $mail->getToAddresses(),
            'bcc' => $mail->getBccAddresses(),
            'message_id' => $mail->getLastMessageID(),
            'queue_id' => $smtp->getLastTransactionID(),
            'smtp_error' => $smtpError,
            'last_server_response' => $lastServerResponse,
            'data_response' => $smtp->lastDataResponse,
            'error' => $errorInfo,
            'elapsed_ms' => $elapsedMs,
        ]);

        $lines = [
            $actualTo . ': FEHLER: ' . $errorInfo,
            '# Attempt-ID: ' . $attemptId,
            '# Message-ID: ' . $mail->getLastMessageID(),
            '# Time: ' . $startedAt,
            '# Host: ' . $mail->Host . ':' . $mail->Port,
            '# From: ' . $mail->From,
            '# Envelope-From: ' . ($mail->Sender !== '' ? $mail->Sender : $mail->From),
            '# Last server response (may be cleanup): ' . $lastServerResponse,
            '# DATA response: ' . trim($smtp->lastDataResponse),
        ];
        if ($checksum !== '') {
            updateMailerResponse($dbAdapter, $checksum, implode("\n", $lines), $elapsedMs, 'failed', $smtpCode);
        }

        // Auch ohne Detail-Diagnose bleibt der Versandfehler intern sichtbar.
        error_log('mailer.php: send failed; attempt_id=' . $attemptId . '; ' . $errorInfo);
        $fullEsc = mysqli_real_escape_string($dbAdapter, 'Attempt-ID: ' . $attemptId . '; ' . $errorInfo);
        mysqli_query($dbAdapter, "INSERT INTO logbook (job, message, full, color) VALUES ('mailer', 'Mailsystem FAILED', '$fullEsc', 'red')");
        $output .= "\nMessage could not be sent. Attempt-ID: " . $attemptId . " *nl* ";
        return false;
    } finally {
        $mail->SMTPDebug = SMTP::DEBUG_OFF;
        $mail->smtpClose();
    }
}

function smtpResponseCode(string $response): int
{
    return preg_match('/^(\d{3})(?:[ \-]|$)/', ltrim($response), $m) ? (int) $m[1] : 0;
}

function updateMailerResponse(mysqli $dbAdapter, string $checksum, string $smtpResponse, int $elapsedMs = 0, string $status = 'sent', int $smtpCode = 0): void
{
    $esc = mysqli_real_escape_string($dbAdapter, $smtpResponse);
    $chkEsc = mysqli_real_escape_string($dbAdapter, $checksum);
    // Bestehendes Dashboard-Schema beibehalten: sent bedeutet SMTP-Annahme.
    $status = $status === 'failed' ? 'failed' : 'sent';
    $elapsed = max(0, $elapsedMs);
    $code = max(0, min(599, $smtpCode));

    if (!mysqli_query($dbAdapter, "UPDATE mailer SET smtp_response = '$esc', status = '$status', smtp_code = $code, elapsed_ms = $elapsed WHERE checksum = '$chkEsc'")) {
        error_log('mailer.php: UPDATE smtp_response failed: ' . mysqli_error($dbAdapter));
    }
}

function appendLog(string $path, string $line): void
{
    if (@file_put_contents($path, $line, FILE_APPEND | LOCK_EX) === false) {
        error_log('mailer.php: Could not append log file: ' . $path);
    }
}

function guidv4($data = null): string
{
    $data = $data ?? random_bytes(16);
    assert(strlen($data) === 16);
    $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
    $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}
