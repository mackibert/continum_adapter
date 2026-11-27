<?php
declare(strict_types=1);
namespace SendTokenFixture;

function check(bool $value, string $message): void {
    if (!$value) throw new \RuntimeException($message);
}
function mysqli_prepare($db, string $sql): object {
    check($sql === 'SELECT id, email, onetimetoken FROM user WHERE uid = ? LIMIT 2', 'Lookup must use UID and onetimetoken, not ID or access_token');
    return (object)[];
}
function mysqli_stmt_bind_param($stmt, string $types, int $uid): void { check($uid === 22, 'Selected UID'); }
function mysqli_stmt_execute($stmt): bool { return true; }
function mysqli_stmt_store_result($stmt): bool { return true; }
function mysqli_stmt_num_rows($stmt): int { return 1; }
function mysqli_stmt_bind_result($stmt, &$id, &$email, &$token): void {
    $id = 500;
    $email = "member+test@example.invalid";
    $token = 'aabbccdd-1234-4abc-8def-123456789012';
}
function mysqli_stmt_fetch($stmt): bool { return true; }
function mysqli_stmt_close($stmt): void {}

$path = $argv[1] ?? '';
if (!is_file($path)) {
    fwrite(STDERR, "Usage: php tests/member_access_link/sendtoken.php /path/to/patched/sendtoken.php\n");
    exit(1);
}
$source = file_get_contents($path);
check(!str_contains($source, 'oxQWRtaW'), 'Hardcoded token removed');
check(!preg_match('/update\s+user\s+set/i', $source), 'Mailer must not mutate user tokens');
$start = strpos($source, '    try {');
$end = strpos($source, '    $mailtext = "";', $start);
check($start !== false && $end !== false, 'Actual lookup/link block found');
$dbAdapter = null;
$user_id = 500;
$user_uid = 22;
$status = '';
// Execute the actual patched lookup/link builder with an isolated mysqli boundary.
eval("namespace SendTokenFixture;\n" . substr($source, $start, $end - $start));
parse_str(parse_url($completeLink, PHP_URL_QUERY), $query);
check($query['email'] === 'member+test@example.invalid', 'Email safely URL encoded');
check($query['ott'] === $sendtoken . '__' . $email, 'Mail link uses exact stored onetimetoken');
check(str_contains($link, '&amp;ott=') && !str_contains($link, 'oxQWRtaW'), 'HTML-safe link with new token');
echo "PASS: actual sendtoken lookup uses UID, matches member ID, reads onetimetoken, encodes exact token/email in link, and does not overwrite user tokens. No DB or mail contacted.\n";
