<?php
declare(strict_types=1);

/**
 * send_generic.php — abwärtskompatibler Ersatz für mailservice/mailer.php.
 *
 * Nimmt weiterhin die alten POST-Felder entgegen (mailtext, empfaenger,
 * subject, [bcc]) und antwortet im alten Stil (immer HTTP 200, *nl*-Marker),
 * damit Website/Drupal ohne Anpassung umgestellt werden kann. Intern läuft
 * jetzt alles über die konsolidierte Fassade DhsMailer inkl. perfektem Logging.
 *
 *   ?debug=1  -> Testmail an schramm@objectix.de
 */

require_once __DIR__ . '/mailer_bootstrap.php';

http_response_code(200);

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        error_log('send_generic FATAL: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        http_response_code(200);
        echo "\nOK *nl* ";
    }
});

if (mailer_cors()) {
    exit; // OPTIONS-Preflight
}

$debug = isset($_GET['debug']);

if ($debug) {
    $empfaenger = 'schramm@objectix.de';
    $subject    = 'testnachricht';
    $mailtext   = 'TEST-BODY';
    $bcc        = '';
} else {
    foreach (['mailtext', 'empfaenger', 'subject'] as $attr) {
        if (!isset($_POST[$attr]) || trim((string) $_POST[$attr]) === '') {
            error_log("send_generic: fehlendes POST-Feld '$attr'");
            echo "Missing $attr *nl* ";
            exit;
        }
    }
    $empfaenger = trim((string) $_POST['empfaenger']);
    $subject    = trim((string) $_POST['subject']);
    $mailtext   = (string) $_POST['mailtext'];
    $bcc        = trim((string) ($_POST['bcc'] ?? ''));
}

// Betreffe, die legitim wiederholt versendet werden dürfen (kein Dedup)
$exemptSubjects = [
    'Ihre Kennwort-Anfrage',
    'Ihr Sprechstundeneintrag wurde übermittelt!',
    'Ihr Registrierungslink',
];
$exempt = in_array($subject, $exemptSubjects, true) || stripos($subject, 'Tagesreport') !== false;

$result = DhsMailer::send([
    'to'           => $empfaenger,
    'subject'      => $subject,
    'html'         => $mailtext,
    'bcc'          => $bcc,
    'source'       => 'website:generic',
    'exempt'       => $exempt,
    'triggered_by' => 'web:' . ($_SERVER['REMOTE_ADDR'] ?? '?'),
]);

echo "$empfaenger $bcc $subject\n";
echo 'Origin: ' . ($result['origin'] ?? '?') . " *nl* ";
echo 'Status: ' . ($result['status'] ?? '?') . " *nl* ";
if (!empty($result['error'])) {
    echo 'Hinweis: ' . $result['error'] . " *nl* ";
}
echo ($result['ok'] ? 'Mail sent!' : 'nicht versendet') . " *nl* ";
