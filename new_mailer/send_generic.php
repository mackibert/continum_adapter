<?php
/**
 * send_generic.php — konsolidierter generischer Mailversand.
 * Ersetzt das alte mailservice/mailer.php (POST: mailtext, empfaenger, subject, [bcc]).
 *
 * Verhalten nach außen bleibt kompatibel:
 *   - antwortet immer mit HTTP 200 + Status-Output (Frontend landet nicht auf Fehlerseite)
 *   - *nl*-Marker im Output beibehalten
 *   - ?debug=1 schickt eine Testmail an schramm@objectix.de
 *
 * Neu / bereinigt:
 *   - Profilwahl DHS/DSHF über SmtpMailer::profileForBody()
 *   - Dublettenschutz über MailLogger (überarbeitet, kein toter Fraud-Check mehr)
 *   - mailer.content = Roh-Mailtext als BLOB
 *   - Prepared Statements statt String-Konkatenation
 */

include '/data/app/paths.php';
include $project_root . 'helper/dbAdapter.php';   // stellt $dbAdapter (mysqli) bereit
require_once '/data/app/vhosts/adapter/core/mailer_bootstrap.php';

http_response_code(200);
$output = '';

register_shutdown_function(function () {
    global $output;
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        error_log('send_generic FATAL: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        http_response_code(200);
        echo "\nFATAL caught: " . $err['message'] . " *nl* \nOK *nl* ";
    }
});

if (mailer_cors()) {
    exit; // OPTIONS-Preflight
}

$debug = isset($_GET['debug']);

if ($debug) {
    $empfaenger = 'dhs@objectix.de';
    $subject    = 'testnachricht';
    $mailtext   = 'TEST-BODY';
    $bcc        = '';
} else {
    foreach (['mailtext', 'empfaenger', 'subject'] as $attr) {
        if (!isset($_POST[$attr]) || $_POST[$attr] === '') {
            error_log("send_generic: Missing POST attribute '$attr'");
            echo "Missing $attr *nl* ";
            exit;
        }
    }
    $empfaenger = $_POST['empfaenger'];
    $subject    = $_POST['subject'];
    $mailtext   = $_POST['mailtext'];
    $bcc        = $_POST['bcc'] ?? '';
}
if ($bcc === '') {
    $bcc = '';
}

$profile  = SmtpMailer::profileForBody($mailtext);
$logger   = new MailLogger($dbAdapter, [
    'dedup_window'    => 0,   // 0 = jede frühere erfolgreiche Sendung blockt
    'exempt_subjects' => [],  // bei Bedarf legitime Wiederholungen eintragen
]);
$checksum = $logger->checksum($empfaenger, $subject, $mailtext);

// ── Dublettenschutz ───────────────────────────────────────────────────────
if ($logger->isDuplicate($checksum, $subject)) {
    $logger->record($empfaenger, $bcc, $subject, $mailtext, $profile, $checksum,
        'Doublette — nicht versendet', MailLogger::STATUS_SKIPPED);
    error_log("send_generic: Doublette unterdrückt an $empfaenger / $subject");
    echo "$empfaenger $bcc $subject\nDoublette unterdrückt *nl* ";
    exit;
}

// ── Versand ─────────────────────────────────────────────────────────────────
$mailer = new SmtpMailer($profile);
$to     = $debug ? 'schramm@objectix.de' : $empfaenger;
$bccArr = $debug ? [] : array_filter([$bcc]);

$ok   = $mailer->send($to, $subject, $mailtext, '', $bccArr);
$resp = $mailer->getSmtpLogText();

$logger->record($to, $debug ? null : $bcc, $subject, $mailtext, $profile, $checksum,
    $resp, $ok ? MailLogger::STATUS_SENT : MailLogger::STATUS_FAILED);

if ($ok) {
    mysqli_query($dbAdapter, "insert into logbook (job, message, full, color) values ('mailer', 'Mailsystem OK', 'Message send', 'green')");
} else {
    error_log('send_generic FEHLER: ' . implode('; ', $mailer->getErrors()));
    mysqli_query($dbAdapter, "insert into logbook (job, message, full, color) values ('mailer', 'Mailsystem FAILED', 'Message could not be sent', 'red')");
}

echo "$to $bcc $subject\n";
echo 'Origin: ' . $profile . " *nl* ";
echo 'smtp_response: ' . $resp . " *nl* ";
echo ($ok ? 'Mail sent!' : 'FEHLER') . " *nl* ";
