<?php
// Namespace und Charset-Konfiguration
header('Content-Type: text/html; charset=utf-8');
mb_internal_encoding('UTF-8');
// Basis-Includes für Library
include_once '/data/app/paths.php';

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;

require_once '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/Exception.php';
require_once '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/PHPMailer.php';
require_once '/data/app/vhosts/adapter/vendor/phpmailer/phpmailer/src/SMTP.php';

include $project_root .	'helper/dbAdapter.php';

$debug=0;

// SMTP-Konfiguration: zentral aus config/mail.env
// Setzt $mailhost, $mailuser, $mailpassword, $mailsendfrom sowie die
// *_DSHF-Varianten und $mail_user/$mail_password (IONOS).
require_once '/data/app/vhosts/adapter/config/mail_config.php';

// Funktion zum Versenden von Mails mit PHPMailer
function mail_mail($to, $bcc, $subject, $message, $sender='info@herzstiftung.de', $sender_email='info@herzstiftung.de', $reply_email='info@herzstiftung.de', $dateien=[], $debug = 0, $sendername = null)
{
    // ==================== ENCODING-NORMALISIERUNG ====================
    $textParams = ['to' => &$to, 'subject' => &$subject, 'message' => &$message, 'sender' => &$sender, 'sender_email' => &$sender_email, 'reply_email' => &$reply_email];

    foreach ($textParams as $name => &$val) {
        if (!is_string($val) || $val === '') continue;
        $val = normalize_utf8($val);
    }
    unset($val);

    if ($sendername !== null && is_string($sendername)) {
        $sendername = normalize_utf8($sendername);
    }
    // =================================================================

    // Herkunft fürs Dashboard: explizit via $GLOBALS['MAIL_SOURCE'] oder aus dem
    // aufrufenden Skript abgeleitet (z.B. cron:stats, cron:sprechstunde).
    $__scriptFile = (string) ($_SERVER['SCRIPT_FILENAME'] ?? ($_SERVER['argv'][0] ?? 'mailerlib'));
    $__mailSource = $GLOBALS['MAIL_SOURCE'] ?? ('cron:' . strtolower(basename($__scriptFile, '.php')));

    $mail = new PHPMailer(true);
    $mail->CharSet = 'UTF-8';
    $mail->Encoding = 'base64';
    
    global $mailhost, $mailuser, $mailpassword, $mailsendfrom, $dbAdapterMailerLib;
    global $mailhost_DSHF, $mailuser_DSHF, $mailpassword_DSHF, $mailsendfrom_DSHF;

    $origin = "DHS";
    if (strpos($message, "Herzforschung") > 0) {
        $origin = "DSHF";
    }

    if ($bcc == "") {
        $bcc = "";
    }

    $messagesize = 0;
    $completeSize=0;
    $infoSize = 22153792;

    foreach ($dateien as $key => $val) {

            if (empty($val)) {
                continue;
            }

            // Grenzwerte wie im Original (ca. 30 MB / 40 MB)
            $maxAttachmentsSize   = 32153792; // ~30,6 MB: bis hier Anhänge erlauben
            $maxTotalMessageSize  = 41153792; // ~39,2 MB: darüber keine Mail mehr mit Anhängen
            
            echo "    [mail_att] Max Anhang-Größe: " . number_format($maxAttachmentsSize / 1024 / 1024, 2) . " MB\n";
            echo "    [mail_att] Max Gesamt-Größe: " . number_format($maxTotalMessageSize / 1024 / 1024, 2) . " MB\n";

            $filePath = is_int($key) ? $val : $key;
            echo "    [mail_att] Prüfe Anhang: " . basename($filePath) . "\n";

            if (!file_exists($filePath) || !is_readable($filePath)) {
                echo "    [mail_att] FEHLER: Anhang nicht lesbar: {$filePath}\n";
                error_log("[mail_att] Anhang nicht lesbar: {$filePath}");
                continue;
            }

            $size = filesize($filePath);
            echo "    [mail_att] Dateigröße: " . number_format($size / 1024, 2) . " KB\n";
            $messagesize += $size;

            // echo "[mail_att]  Anhang: {$filePath} ({$size} Bytes), Gesamt: {$messagesize}\n";

            // Obergrenze für gesamte Nachricht prüfen
            if ($messagesize > $maxTotalMessageSize) {
                echo "    [mail_att] WARNUNG: Maximale Nachrichtengröße überschritten (" . number_format($messagesize / 1024 / 1024, 2) . " MB)\n";
                $tooBig = true;
                $skipped[] = $filePath;
                error_log("[mail_att] Nachricht zu groß, weitere Anhänge werden nicht angefügt. Gesamtgröße: {$messagesize}");
                break;
            }

            // Obergrenze für Anhänge -> diesen und weitere Anhänge nicht mehr anhängen
            if ($messagesize > $maxAttachmentsSize) {
                echo "    [mail_att] WARNUNG: Anhang übersprungen wegen Größenbeschränkung\n";
                $skipped[] = $filePath;
                error_log("[mail_att] Anhang wegen Größe ausgelassen: {$filePath}");
                continue;
            }

            // consultationfileid ist der Name der Datei (UUID)
            $fileId       = basename($filePath);
            $displayName  = getFilename($dbAdapterMailerLib, $fileId);
            if (!$displayName) {
                $displayName = $fileId; // Fallback
            }
            echo "    [mail_att] Füge Anhang hinzu: " . $displayName . "\n";

            $mail->addAttachment($filePath, $displayName);
        }

        if ($messagesize > $infoSize) {
            echo "    [mail_att] FEHLER: Nachricht zu groß, Anhänge wurden ausgelassen.\n";
            error_log("[mail_att] Nachricht zu groß, Anhänge wurden ausgelassen. Gesamtgröße: {$messagesize}");
            
            $warningText = "[INFO] Die Nachricht wurde versucht mit großen Anhängen versendet, da die Gesamtgröße von " 
                         . number_format($messagesize / 1024 / 1024, 2) 
                         . " MB allerdings ungewöhnlich groß ist, kann es sein, dass sie nicht ankommt. "
                         . "In diesem Fall informieren Sie bitte den Absender für weitere Informationen.\n\n"
                         . "Ursprüngliche Nachricht:\n\n" 
                         . $message;
            
            mail_mail(
                "sprechstunde@herzstiftung.de", 
                "schramm@objectix.de", 
                "!Achtung: " . $subject, 
                $warningText, 
                $sender, 
                $sender_email, 
                $reply_email, 
                [], 
                $debug, 
                $sendername
            );

            // Optional: Mail trotzdem ohne Anhänge senden oder Abbruch
            // return false; // Abbruch
        } 


    try {
        if ($origin == "DHS") {
            // Provide a plain UTF-8 sender name; PHPMailer will encode it according to CharSet
            $sendername = $sendername ?? "Deutsche Herzstiftung e.V.";
            $mail->Host     = $mailhost;
            $mail->Username = $mailuser;
            $mail->Password = $mailpassword;
            $mail->setFrom('info@herzstiftung.de', $sendername);
            $mail->addReplyTo('info@herzstiftung.de', '');
        } else {
            // Provide a plain UTF-8 sender name; PHPMailer will encode it according to CharSet
            $sendername = $sendername ?? "Deutsche Stiftung für Herzforschung";
            $mail->Host     = $mailhost_DSHF;
            $mail->Username = $mailuser_DSHF;
            $mail->Password = $mailpassword_DSHF;
            $mail->setFrom('info@dshf.de', $sendername);
            $mail->addReplyTo('info@dshf.de', '');
        }

        $mail->isSMTP();
        $mail->SMTPAuth   = true;
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = 587;
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $message;
        $mail->AltBody = strip_tags($message);

        if ($debug == 1) {
            $mail->addAddress('schramm@objectix.de', 'DHS');
            $mail->Subject = "DEBUG! " . $subject;
        } else {
            $mail->addAddress($to, 'herzstiftung.de');
            // BCC nur setzen, wenn vorhanden – addBcc('') wirft im Exception-Modus
            // "Invalid address: (bcc):" und würde den gesamten Versand abbrechen.
            if ($bcc !== '') {
                $mail->addBcc($bcc, 'herzstiftung.de');
            }
        }

        $__mailT0 = microtime(true);
        $mail->send();
        $__elapsedMs = (int) round((microtime(true) - $__mailT0) * 1000);
        $__smtpCode  = 250; // send() wirft bei Fehler -> Erfolg entspricht Code 250

    
        // Ensure DB connection uses utf8mb4 so multi-byte characters are stored correctly
        @mysqli_set_charset($dbAdapterMailerLib, 'utf8mb4');

	// Sanitize for DB logging – strip 4-byte chars that utf8mb3 cannot store
        $dbTo      = strip_4byte_utf8($to);
        $dbSubject = strip_4byte_utf8($subject);
        $dbMessage = strip_4byte_utf8($message);
        
	// Use prepared statement to avoid charset/escaping issues
        $attempts = 0;
        $inserted = false;
        $lastException = null;

        // ── Rich-Logging fürs Dashboard (Woher/Was/Wohin, Status, Timing) ─────────
        // Primärer Log-Pfad über MailLogger; bei Fehler greift der Legacy-Insert unten.
        try {
            require_once '/data/app/vhosts/adapter/core/MailLogger.php';
            $__from   = ($origin === 'DSHF') ? 'info@dshf.de' : 'info@herzstiftung.de';
            $__fromNm = $sendername ?? ($origin === 'DSHF'
                          ? 'Deutsche Stiftung für Herzforschung'
                          : 'Deutsche Herzstiftung e.V.');
            $__src    = $__mailSource;
            (new MailLogger($dbAdapterMailerLib))->record([
                'to'            => $dbTo,
                'bcc'           => ($debug == 1 ? '' : (string) $bcc),
                'subject'       => $dbSubject,
                'content'       => $dbMessage,
                // content_text bewusst leer: Spalte wird im Dashboard nicht angezeigt;
                // das HTML steht bereits in `content`. Spart ~50% Zeilenwachstum.
                'content_text'  => '',
                'checksum'      => hash('sha256', $dbTo . $dbSubject . microtime(true) . random_int(0, PHP_INT_MAX)),
                'source'        => $__src,
                'origin'        => $origin,
                'from_email'    => $__from,
                'from_name'     => $__fromNm,
                'smtp_response' => (($debug == 1) ? 'schramm@objectix.de' : $dbTo) . ': ' . $__smtpCode . ' 2.0.0 OK',
                'status'        => MailLogger::STATUS_SENT,
                'smtp_code'     => $__smtpCode,
                'elapsed_ms'    => $__elapsedMs,
                'triggered_by'  => $__src,
            ]);
            $inserted = true;
            echo "[INFO] Rich-Logging (" . $to . ") in mailer...\n";
        } catch (\Throwable $__logEx) {
            error_log('[WARN] Rich-Logging fehlgeschlagen, Fallback auf Legacy-Insert: ' . $__logEx->getMessage());
        }

        while ($attempts < 2 && !$inserted) {
            try {
                $stmt = mysqli_prepare($dbAdapterMailerLib, "INSERT INTO mailer (address, subject, content) VALUES (?, ?, ?)");
                if ($stmt) {
		    
		    mysqli_stmt_bind_param($stmt, 'sss', $dbTo, $dbSubject, $dbMessage);
        
	            // mysqli_stmt_bind_param($stmt, 'sss', $to, $subject, $message);
                    mysqli_stmt_execute($stmt);
                    mysqli_stmt_close($stmt);
                    echo "[INFO] Logging (" . $to . ") in mailer (prepared)...\n";
                    $inserted = true;
                    break;
                } else {
                    throw new Exception('Prepared statement creation failed');
                }
            } catch (\mysqli_sql_exception $e) {
                $lastException = $e;
                $msg = $e->getMessage();
                // If collation conversion error, try with legacy utf8 (utf8mb3) and retry once
                if ((strpos($msg, 'Conversion from collation') !== false || strpos($msg, 'utf8mb3') !== false) && $attempts === 0) {
                    @mysqli_set_charset($dbAdapterMailerLib, 'utf8');
                    $attempts++;
                    continue;
                }
                break;
            } catch (Exception $e) {
                $lastException = $e;
                break;
            }
        }

        if (!$inserted) {
            // Final fallback: escape values and insert
            if (isset($lastException)) {
                error_log('[WARN] Mailer DB insert failed with exception: ' . $lastException->getMessage());
            }

            // Try to detect target column charset/collation so we can convert accordingly
            $targetCharset = 'UTF-8';
            $q = "SELECT CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='mailer' AND COLUMN_NAME='content' LIMIT 1";
            $res = @mysqli_query($dbAdapterMailerLib, $q);
            if ($res && $row = mysqli_fetch_assoc($res)) {
                $cs = strtolower($row['CHARACTER_SET_NAME'] ?? '');
                if (strpos($cs, 'latin1') !== false || strpos($cs, 'latin') !== false) {
                    $targetCharset = 'ISO-8859-1';
                } elseif (strpos($cs, 'utf8mb4') !== false) {
                    $targetCharset = 'UTF-8';
                } elseif (strpos($cs, 'utf8') !== false) {
                    $targetCharset = 'UTF-8';
                } else {
                    $targetCharset = 'UTF-8';
                }
            }

            // Set connection charset to match target where possible
            if (strtoupper($targetCharset) === 'ISO-8859-1') {
                @mysqli_set_charset($dbAdapterMailerLib, 'latin1');
            } else {
                @mysqli_set_charset($dbAdapterMailerLib, 'utf8');
            }

            // Normalize/convert strings into the target charset to avoid conversion errors
            $fields = ['to' => &$to, 'subject' => &$subject, 'message' => &$message];
            foreach ($fields as $k => &$val) {
                if (!is_string($val) || $val === '') continue;
                $det = null;
                if (function_exists('mb_detect_encoding')) {
                    $det = mb_detect_encoding($val, ['UTF-8', 'ISO-8859-1', 'WINDOWS-1252', 'ASCII'], true);
                }
                $det = $det ?: 'ISO-8859-1';
                // If target is UTF-8, ensure value is UTF-8
                if (strtoupper($targetCharset) === 'UTF-8') {
                    if ($det !== 'UTF-8') {
                        if (function_exists('iconv')) {
                            $converted = @iconv($det, 'UTF-8//TRANSLIT//IGNORE', $val);
                            if ($converted !== false) {
                                $val = $converted;
                            } else {
                                $val = mb_convert_encoding($val, 'UTF-8', $det);
                            }
                        } else {
                            $val = mb_convert_encoding($val, 'UTF-8', $det);
                        }
                    }
                } else {
                    // target is ISO-8859-1 (latin1)
                    if ($det !== 'ISO-8859-1') {
                        if (function_exists('iconv')) {
                            $converted = @iconv($det, 'ISO-8859-1//TRANSLIT//IGNORE', $val);
                            if ($converted !== false) {
                                $val = $converted;
                            } else {
                                $val = mb_convert_encoding($val, 'ISO-8859-1', $det);
                            }
                        } else {
                            $val = utf8_decode($val);
                        }
                    }
                }
            }

            $sql_admin = ("INSERT INTO mailer (address, subject, content) VALUES ('" . mysqli_real_escape_string($dbAdapterMailerLib, $dbTo) . "', '" . mysqli_real_escape_string($dbAdapterMailerLib, $dbSubject) . "', '" . mysqli_real_escape_string($dbAdapterMailerLib, $dbMessage) . "')");

            //$sql_admin = ("INSERT INTO mailer (address, subject, content) VALUES ('" . mysqli_real_escape_string($dbAdapterMailerLib, $to) . "', '" . mysqli_real_escape_string($dbAdapterMailerLib, $subject) . "', '" . mysqli_real_escape_string($dbAdapterMailerLib, $message) . "')");
            echo "[WARN] Prepared statement failed or thrown, using escaped query.\n";
            mysqli_query($dbAdapterMailerLib, $sql_admin);
        }
        
        return true;
    } catch (Exception $e) {
        // Fehlerbehandlung – Fehlversand fürs Dashboard protokollieren (best effort)
        try {
            require_once '/data/app/vhosts/adapter/core/MailLogger.php';
            $__foDSHF = (($origin ?? 'DHS') === 'DSHF');
            (new MailLogger($dbAdapterMailerLib))->record([
                'to'            => (string) $to,
                'bcc'           => ($debug == 1 ? '' : (string) $bcc),
                'subject'       => (string) $subject,
                'content'       => (string) $message,
                'content_text'  => '',
                'checksum'      => hash('sha256', $to . $subject . microtime(true) . random_int(0, PHP_INT_MAX)),
                'source'        => $__mailSource,
                'origin'        => $origin ?? 'DHS',
                'from_email'    => $__foDSHF ? 'info@dshf.de' : 'info@herzstiftung.de',
                'smtp_response' => 'FEHLER: ' . $e->getMessage(),
                'status'        => MailLogger::STATUS_FAILED,
            ]);
        } catch (\Throwable $__logEx2) {
            error_log('[WARN] Fehler-Logging fehlgeschlagen: ' . $__logEx2->getMessage());
        }
        return false;
    }
}

/////////////////////////////////////
// get Filename for fileId

function getFilename($dbAdapter, $id) {
    
    $sql = ("select * from consultation_file where consultationfileid=\"" . $id . "\"");
    // echo $sql;
    $result = $dbAdapter->query($sql);
    foreach ($result as $row) {
        if (isset($row)) {
            echo "    [getFilename] Dateiname für UUID " . $id . ": " . $row['filename'] . "\n";
            return $row['filename'];
        }
    }
    echo "    [getFilename] WARNUNG: Kein Dateiname gefunden für UUID: " . $id . "\n";
    return null;
}

/**
 * Robust UTF-8 normalization (handles Windows-1252 quotes/dashes)
 */
function normalize_utf8($val): string {
    if (!is_string($val) || $val === '') return (string)$val;

    // HTML entities → UTF-8
    $val = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');

    // Already valid UTF-8
    if (mb_check_encoding($val, 'UTF-8')) return $val;

    // Try common legacy encodings (Windows-1252 includes ’ – „ ”)
    $converted = @mb_convert_encoding($val, 'UTF-8', 'WINDOWS-1252, ISO-8859-1, UTF-8');
    if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
        return $converted;
    }

    // Last resort: drop invalid sequences
    return mb_convert_encoding($val, 'UTF-8', 'UTF-8');
}

/**
 * Remove 4-byte UTF-8 characters (emojis, etc.) that utf8mb3 columns cannot store.
 */
function strip_4byte_utf8(string $str): string {
    return preg_replace('/[\x{10000}-\x{10FFFF}]/u', '', $str);
}



