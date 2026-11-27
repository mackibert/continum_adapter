<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$source = file_get_contents(__DIR__ . '/../../index.php');
$start = strpos($source, '    var memberMailLogsLoaded = false;');
$end = strpos($source, '    function sendAccessLink(', $start);
$script = preg_replace('/<\?=[\s\S]*?\?>/', '42', substr($source, $start, $end - $start));
preg_match('/    function escH\(s\) \{[\s\S]*?\n    \}/', $source, $escapeFunction);
?>
<!doctype html>
<html lang="de">
<meta charset="utf-8">
<title>Member mail-log UI fixture</title>
<div id="section-mailer">
    <button id="member-mail-logs-refresh">Logs aktualisieren</button>
    <div id="member-mail-logs-result" aria-live="polite"></div>
</div>
<script>
let requests = 0;
let failRequest = false;
window.fetch = async function(url) {
    requests++;
    if (url !== 'index.php?action=member_mail_logs&uid=42') throw new Error('Unexpected URL: ' + url);
    await new Promise(resolve => setTimeout(resolve, 50));
    return {
        ok: !failRequest,
        json: async () => failRequest ? {ok: false, error: 'Kein Zugang'} : {
            ok: true, email: 'member@example.invalid', imported_at: '20.10.2026 05:40:00',
            warnings: ['Teilbestand <warning>'], files: ['mail.log.2.xz'],
            entries: [{
                status: 'sent', files: ['mail.log.2.xz'], queue: 'mx:ABC123',
                line: '<img src=x onerror=alert(1)> status=sent'
            }]
        }
    };
};
<?= $script . "\n" . $escapeFunction[0] ?>
</script>
</html>
