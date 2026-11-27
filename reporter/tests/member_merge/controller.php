<?php
declare(strict_types=1);

$directory = sys_get_temp_dir() . '/dhs-member-merge-controller-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
mkdir($directory . '/lib', 0700);
function check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
}
try {
    copy(__DIR__ . '/../../member_merge.php', $directory . '/member_merge.php');
    copy(__DIR__ . '/../../lib/member_merge.php', $directory . '/lib/member_merge.php');
    file_put_contents($directory . '/config.php', <<<'PHP'
<?php
function requireLogin(): void {}
function requireModule(string $name): void {
    if (empty($_SESSION['module'])) { http_response_code(403); echo 'MODULE DENIED'; exit; }
}
function canDelete(): bool { return !empty($_SESSION['delete']); }
function csrfToken(): string { return 'fixture-token'; }
function verifyCsrf(): bool { return ($_POST['csrf_token'] ?? '') === csrfToken(); }
function e($value): string { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function setFlash(string $kind, string $message): void { $_SESSION['flash'] = [$kind, $message]; }
function getDb(): PDO {
    static $db;
    return $db ??= new PDO('sqlite:' . __DIR__ . '/fixture.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
}
PHP);
    file_put_contents($directory . '/layout.php', "<?php\nfunction layoutStart(string \$title, string \$active): void { echo '<html><body>'; }\nfunction layoutEnd(): void { echo '</body></html>'; }\n");
    file_put_contents($directory . '/request.php', <<<'PHP'
<?php
$_SESSION = json_decode(file_get_contents(__DIR__ . '/state.json'), true, 512, JSON_THROW_ON_ERROR);
register_shutdown_function(static function(): void { file_put_contents(__DIR__ . '/state.json', json_encode($_SESSION, JSON_THROW_ON_ERROR)); });
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
require __DIR__ . '/member_merge.php';
PHP);
    file_put_contents($directory . '/state.json', json_encode(['module' => true, 'delete' => true, 'admin_user' => 'controller-test']));
    $db = new PDO('sqlite:' . $directory . '/fixture.sqlite', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec("CREATE TABLE user(uid INTEGER PRIMARY KEY,id TEXT,email TEXT,firstname TEXT,protected_user INTEGER);
        INSERT INTO user VALUES(11,'500','master@example.invalid','Master',0),(22,'500','slave@example.invalid','Slave',0);
        CREATE TABLE user_history(email TEXT,timestamp TEXT,action TEXT,activity TEXT);
        CREATE TABLE z2(email TEXT);
        INSERT INTO z2 VALUES('slave@example.invalid');");
    function request(array $post): string {
        global $directory;
        $process = proc_open([PHP_BINARY, $directory . '/request.php', json_encode($post, JSON_THROW_ON_ERROR)], [
            0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        check(proc_close($process) === 0 && !str_contains($err, 'Fatal error') && !str_contains($err, 'Warning:'), 'Controller runtime: ' . $err);
        return $out;
    }
    $start = ['csrf_token' => 'fixture-token', 'master' => '11', 'slave' => '22'];
    $html = request($start);
    check(str_contains($html, 'Merge-Vorschau prüfen') && str_contains($html, 'choices[firstname]'), 'Actual select form rendered');
    check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 2, 'Selection read-only');
    $preview = $start + ['phase' => 'preview', 'choices' => ['firstname' => 'slave']];
    $html = request($preview);
    check(str_contains($html, 'confirm-merge') && str_contains($html, 'z2.email') && str_contains($html, 'Slave'), 'Actual final preview rendered');
    check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 2, 'Preview read-only');
    $state = json_decode(file_get_contents($directory . '/state.json'), true);
    $ticket = array_key_first($state['member_merge']);
    $execute = ['csrf_token' => 'fixture-token', 'phase' => 'execute', 'ticket' => $ticket];
    check(str_contains(request($execute), 'endgültige Löschung'), 'Explicit deletion confirmation required');
    check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 2, 'Unconfirmed merge did not delete');
    check(str_contains(request(array_replace($execute, ['csrf_token' => 'bad', 'confirm' => '1'])), 'CSRF'), 'CSRF rejected');
    $state = json_decode(file_get_contents($directory . '/state.json'), true);
    $state['delete'] = false;
    file_put_contents($directory . '/state.json', json_encode($state));
    check(str_contains(request($execute + ['confirm' => '1']), 'Keine Berechtigung'), 'Delete permission enforced at execution');
    $state['delete'] = true; $state['module'] = false;
    file_put_contents($directory . '/state.json', json_encode($state));
    check(request($execute + ['confirm' => '1']) === 'MODULE DENIED', 'Module permission enforced');
    $state['module'] = true;
    file_put_contents($directory . '/state.json', json_encode($state));
    request($execute + ['confirm' => '1', 'choices' => ['firstname' => 'master'], 'slave' => '999']);
    check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 1, 'Actual confirmation merged');
    check($db->query('SELECT firstname FROM user')->fetchColumn() === 'Slave', 'Execution uses confirmed server-side choices, not tampered POST');
    check($db->query('SELECT email FROM z2')->fetchColumn() === 'master@example.invalid', 'Actual controller moved relation');
    check($db->query('SELECT action FROM user_history')->fetchColumn() === 'merge', 'Audit persisted');
    check(str_contains(request($execute + ['confirm' => '1']), 'Vorschau abgelaufen'), 'Replay prevented');
    echo "PASS: actual select/preview/execute controller, read-only preview, CSRF, module/delete permission, explicit confirmation, server-side choices, persistence, audit and replay prevention.\n";
} finally {
    $db = null;
    foreach (['member_merge.php', 'lib/member_merge.php', 'config.php', 'layout.php', 'request.php', 'state.json', 'fixture.sqlite'] as $file) {
        if (file_exists($directory . '/' . $file)) unlink($directory . '/' . $file);
    }
    rmdir($directory . '/lib');
    rmdir($directory);
}
