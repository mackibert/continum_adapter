<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/member_access_link.php';

function check(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function functionSource(string $source, string $name): string {
    $start = strpos($source, 'function ' . $name . '(');
    if ($start === false) throw new RuntimeException('Function missing: ' . $name);
    $end = strpos($source, "\nfunction ", $start + 1);
    return substr($source, $start, $end === false ? null : $end - $start);
}
$source = file_get_contents(__DIR__ . '/../../index.php');
eval(functionSource($source, 'memberTokenUuidV4'));
$directory = sys_get_temp_dir() . '/dhs-access-link-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
mkdir($directory . '/lib', 0700);
try {
    $db = new PDO('sqlite:' . $directory . '/fixture.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec("CREATE TABLE user(uid INTEGER,id INTEGER,email TEXT,status TEXT,onetimetoken TEXT,access_token TEXT,password TEXT);
        INSERT INTO user VALUES(11,500,'master@example.invalid','ok','old-token','keep-access','keep-password');
        INSERT INTO user VALUES(22,500,'other@example.invalid','ok','other-token','other-access','other-password');");
    $member = memberPrepareAccessLink($db, 11, 500, 'memberTokenUuidV4');
    $token = $db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn();
    check((bool)preg_match('/^[a-f0-9-]{36}$/D', $token) && $token !== 'old-token', 'Fresh UUID persisted');
    check(!isset($member['onetimetoken']) && !$db->inTransaction(), 'Committed result without token exposure');
    check($db->query('SELECT onetimetoken FROM user WHERE uid=22')->fetchColumn() === 'other-token', 'Same ID different UID untouched');
    check($db->query('SELECT access_token FROM user WHERE uid=11')->fetchColumn() === 'keep-access', 'Access token unchanged');
    check($db->query('SELECT password FROM user WHERE uid=11')->fetchColumn() === 'keep-password', 'Password unchanged');
    memberPrepareAccessLink($db, 11, 500, 'memberTokenUuidV4');
    check($db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn() !== $token, 'Repeated send generates different token');
    foreach ([[11, 999], [0, 500], [99, 500]] as [$uid, $id]) {
        $failed = false;
        try { memberPrepareAccessLink($db, $uid, $id, 'memberTokenUuidV4'); } catch (RuntimeException | InvalidArgumentException) { $failed = true; }
        check($failed && !$db->inTransaction(), 'Invalid selection rejected');
    }
    $before = $db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn();
    $failed = false;
    try { memberPrepareAccessLink($db, 11, 500, static fn(): string => $before); } catch (RuntimeException) { $failed = true; }
    check($failed, 'Unchanged token rejected');
    $db->exec("CREATE TRIGGER fail_token BEFORE UPDATE OF onetimetoken ON user BEGIN SELECT RAISE(ABORT,'fixture DB failure'); END");
    $failed = false;
    try { memberPrepareAccessLink($db, 11, 500, 'memberTokenUuidV4'); } catch (PDOException) { $failed = true; }
    check($failed && !$db->inTransaction() && $db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn() === $before, 'Write failure rolls back');
    $db->exec('DROP TRIGGER fail_token');
    $db->exec("INSERT INTO user SELECT * FROM user WHERE uid=11");
    $failed = false;
    try { memberPrepareAccessLink($db, 11, 500, 'memberTokenUuidV4'); } catch (RuntimeException) { $failed = true; }
    check($failed, 'Duplicate physical UID rejected');
    $db->exec('DELETE FROM user WHERE rowid=(SELECT MAX(rowid) FROM user)');
    $db->exec("UPDATE user SET email='invalid' WHERE uid=11");
    $failed = false;
    try { memberPrepareAccessLink($db, 11, 500, 'memberTokenUuidV4'); } catch (RuntimeException) { $failed = true; }
    check($failed && $db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn() === $before, 'Invalid email does not rotate');
    $db->exec("UPDATE user SET email='master@example.invalid' WHERE uid=11");
    copy(__DIR__ . '/../../lib/member_access_link.php', $directory . '/lib/member_access_link.php');
    $controller = "<?php\nnamespace AccessLinkFixture;\nuse Throwable;\nuse PDOException;\n"
        . functionSource($source, 'memberTokenUuidV4') . "\n"
        . str_replace("'memberTokenUuidV4'", "__NAMESPACE__ . '\\\\memberTokenUuidV4'", functionSource($source, 'handleSendToken')) . "\n";
    $controller .= <<<'PHP'
function verifyCsrf(): bool { return $GLOBALS['scenario'] !== 'csrf'; }
function getDb(): \PDO {
    static $db;
    return $db ??= new \PDO('sqlite:' . __DIR__ . '/fixture.sqlite', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
}
function memberPrepareAccessLink(\PDO $db, int $uid, int $id, callable $ignored): array {
    return \memberPrepareAccessLink($db, $uid, $id, __NAMESPACE__ . '\\memberTokenUuidV4');
}
function curl_init(string $url): object {
    if ($url !== 'https://adapter-neu.herzstiftung.de/tokentool/sendtoken.php?id=500&uid=11') throw new \RuntimeException('Wrong adapter target');
    return (object)[];
}
function curl_setopt_array($curl, array $options): bool { return true; }
function curl_exec($curl): string|false {
    // Independent connection models the token mailer reading the committed DB value.
    $reader = new \PDO('sqlite:' . __DIR__ . '/fixture.sqlite');
    $token = $reader->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn();
    if ($token === $GLOBALS['previous'] || !preg_match('/^[a-f0-9-]{36}$/D', $token)) throw new \RuntimeException('Mailer saw old/uncommitted token');
    file_put_contents(__DIR__ . '/sent.json', json_encode(['token' => $token, 'url' => 'registration_via_email?ott=' . $token]));
    if ($GLOBALS['scenario'] === 'overwrite') $reader->exec("UPDATE user SET onetimetoken='overwritten-fixture' WHERE uid=11");
    return $GLOBALS['scenario'] === 'transport' ? false : 'Queued';
}
function curl_getinfo($curl, int $key): int { return $GLOBALS['scenario'] === 'transport' ? 0 : 200; }
function curl_error($curl): string { return 'fixture transport error'; }
function curl_close($curl): void {}
require_once __DIR__ . '/lib/member_access_link.php';
$GLOBALS['scenario'] = $argv[1];
$GLOBALS['previous'] = getDb()->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn();
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SESSION = ['admin_user' => 'fixture'];
$_POST = ['uid' => '11', 'id' => $GLOBALS['scenario'] === 'stale' ? '501' : '500'];
handleSendToken();
PHP;
    file_put_contents($directory . '/controller.php', $controller);
    foreach (['success', 'transport', 'csrf', 'stale', 'db-failure', 'overwrite'] as $scenario) {
        if (file_exists($directory . '/sent.json')) unlink($directory . '/sent.json');
        if ($scenario === 'db-failure') $db->exec("CREATE TRIGGER fail_token BEFORE UPDATE OF onetimetoken ON user BEGIN SELECT RAISE(ABORT,'fixture DB failure'); END");
        $before = $db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn();
        $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', $directory . '/controller.php', $scenario], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        check(is_resource($process), 'Controller launched');
        $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        check(proc_close($process) === 0 && !str_contains($error, 'Fatal error'), 'Controller execution: ' . $error);
        $json = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        check($json['ok'] === ($scenario === 'success'), 'Correct controller response: ' . $scenario . ' ' . $output);
        $after = $db->query('SELECT onetimetoken FROM user WHERE uid=11')->fetchColumn();
        if ($scenario === 'overwrite') {
            check($json['error'] === 'Tokenprüfung nach Versand fehlgeschlagen' && $after === 'overwritten-fixture', 'External overwrite explicitly rejected without replacing mailed token');
        } elseif (in_array($scenario, ['success', 'transport'], true)) {
            $sent = json_decode(file_get_contents($directory . '/sent.json'), true, 512, JSON_THROW_ON_ERROR);
            check($sent['token'] === $after && $after !== $before && str_ends_with($sent['url'], $after), 'Mailer link uses committed new token: ' . $scenario);
            if ($scenario === 'success') check($json['onetimetoken'] === $after, 'Verified token returned for refreshing detail display');
        } else {
            check(!file_exists($directory . '/sent.json') && $after === $before, 'No send/token mutation after rejected request: ' . $scenario);
        }
        if ($scenario === 'db-failure') $db->exec('DROP TRIGGER fail_token');
    }
    echo "PASS: fresh UUID per send, UID isolation despite duplicate ID, unchanged credentials, commit-before-mail, simulated mail link token equality, transport failure preservation, DB failure rollback/no send, CSRF/stale/invalid/ambiguous selection. No real mail or application config used.\n";
} finally {
    $db = null;
    foreach (['fixture.sqlite', 'controller.php', 'sent.json', 'lib/member_access_link.php'] as $file) {
        if (file_exists($directory . '/' . $file)) unlink($directory . '/' . $file);
    }
    rmdir($directory . '/lib');
    rmdir($directory);
}
