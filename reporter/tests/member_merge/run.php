<?php
declare(strict_types=1);
require_once __DIR__ . '/../../lib/member_merge.php';
set_error_handler(static function(int $level, string $message): never { throw new RuntimeException($message); });
function check(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException($label);
}
function fixture(): PDO {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $db->exec("CREATE TABLE user(uid INTEGER PRIMARY KEY, id TEXT, email TEXT UNIQUE, firstname TEXT, lastname TEXT, status TEXT, role TEXT, password TEXT, access_token TEXT, onetimetoken TEXT, protected_user INTEGER, history TEXT, timestamp TEXT);
        INSERT INTO user VALUES(11,'500','master@example.invalid','Master','Alt','ok','admin','master-secret','master-access','master-ott',0,'Master history','2026-01-01');
        INSERT INTO user VALUES(22,'500','slave@example.invalid','Slave','Neu','ok','user','slave-secret','slave-access','slave-ott',0,'Slave history','2026-02-01');
        CREATE TABLE z2(id INTEGER PRIMARY KEY, email TEXT, identifikation TEXT);
        INSERT INTO z2 VALUES(1,'master@example.invalid','A'),(2,'slave@example.invalid','B');
        CREATE TABLE mailer(id INTEGER PRIMARY KEY, address TEXT, content TEXT);
        INSERT INTO mailer VALUES(1,'slave@example.invalid','Original mail to slave@example.invalid');
        CREATE TABLE newsletter(id INTEGER PRIMARY KEY,email TEXT,remove INTEGER);
        INSERT INTO newsletter VALUES(1,'slave@example.invalid',1);
        CREATE TABLE ticket(id INTEGER PRIMARY KEY,member_uid INTEGER,member_email TEXT,from_email TEXT);
        INSERT INTO ticket VALUES(1,22,'slave@example.invalid','slave@example.invalid');
        CREATE TABLE consultation(id INTEGER PRIMARY KEY,userid TEXT);
        INSERT INTO consultation VALUES(1,'500');
        CREATE TABLE user_history(id INTEGER PRIMARY KEY,email TEXT,timestamp TEXT,action TEXT,activity TEXT);
        INSERT INTO user_history VALUES(1,'slave@example.invalid','2026-01-01','edit','old event');
        CREATE TABLE adapter_credentials(subject TEXT PRIMARY KEY,principal TEXT,password_hash TEXT,version INTEGER,updated_at INTEGER);
        INSERT INTO adapter_credentials VALUES('user:11','master@example.invalid','master-hash',1,0),('user:22','slave@example.invalid','slave-hash',1,0);
        CREATE TABLE adapter_sessions(subject TEXT,revoked_at INTEGER);
        INSERT INTO adapter_sessions VALUES('user:11',NULL),('user:22',NULL);
        CREATE TABLE adapter_tokens(subject TEXT,consumed_at INTEGER);
        INSERT INTO adapter_tokens VALUES('user:11',NULL),('user:22',NULL);
        CREATE TABLE adapter_uploads(subject TEXT);
        INSERT INTO adapter_uploads VALUES('user:22');
        CREATE TABLE adapter_submissions(subject TEXT);
        INSERT INTO adapter_submissions VALUES('user:22');
        CREATE TABLE adapter_access_allowlist(email TEXT PRIMARY KEY,enabled INTEGER);
        INSERT INTO adapter_access_allowlist VALUES('slave@example.invalid',1);
        CREATE TABLE ba(email TEXT,password TEXT);
        INSERT INTO ba VALUES('slave@example.invalid','ba-secret');");
    return $db;
}
function rejected(callable $action, string $label): void {
    $error = null;
    try { $action(); } catch (Throwable $caught) { $error = $caught; }
    check($error !== null, $label);
}
function executeMerge(PDO $db, array $choices = []): void {
    $service = new MemberMerge($db);
    $pair = $service->pair(11, 22);
    $plan = $service->plan($pair, $service->values($pair, $choices));
    $service->execute(11, 22, $choices, MemberMerge::fingerprint($pair), $plan, 'test-admin');
}
$db = fixture();
executeMerge($db, ['firstname' => 'slave', 'role' => 'slave', 'password' => 'slave']);
$master = $db->query('SELECT * FROM user')->fetch();
check((int)$master['uid'] === 11 && (int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 1, 'Master UID retained, slave removed');
check($master['firstname'] === 'Slave' && $master['lastname'] === 'Alt', 'Per-field selection');
check($master['role'] === 'admin' && $master['password'] === 'master-secret' && $master['access_token'] === 'master-access', 'No privilege or credential migration');
check($master['history'] === "Master history\nSlave history", 'History preserved');
check((int)$db->query("SELECT COUNT(*) FROM z2 WHERE email='master@example.invalid'")->fetchColumn() === 2, 'Orders moved');
check($db->query('SELECT address FROM mailer')->fetchColumn() === 'master@example.invalid', 'Mail associated');
check($db->query('SELECT content FROM mailer')->fetchColumn() === 'Original mail to slave@example.invalid', 'Mail content immutable');
check($db->query('SELECT email FROM newsletter')->fetchColumn() === 'master@example.invalid', 'Unsubscribe retained');
$ticket = $db->query('SELECT * FROM ticket')->fetch();
check((int)$ticket['member_uid'] === 11 && $ticket['member_email'] === 'master@example.invalid' && $ticket['from_email'] === 'slave@example.invalid', 'Ticket reassigned, original sender preserved');
check($db->query('SELECT userid FROM consultation')->fetchColumn() === '500', 'Shared member ID unchanged');
check($db->query("SELECT revoked_at FROM adapter_sessions WHERE subject='user:22'")->fetchColumn() !== null, 'Slave session revoked');
check($db->query("SELECT revoked_at FROM adapter_sessions WHERE subject='user:11'")->fetchColumn() === null, 'Unchanged master session retained');
check((int)$db->query('SELECT COUNT(*) FROM adapter_credentials')->fetchColumn() === 1, 'Slave credential removed');
check($db->query('SELECT subject FROM adapter_uploads')->fetchColumn() === 'user:11', 'Uploads reassigned');
check($db->query('SELECT subject FROM adapter_submissions')->fetchColumn() === 'user:11', 'Submissions reassigned');
check($db->query('SELECT email FROM ba')->fetchColumn() === 'slave@example.invalid', 'Independent BA identity unchanged');
check($db->query('SELECT email FROM adapter_access_allowlist')->fetchColumn() === 'slave@example.invalid', 'No grant migration');
$audit = $db->query("SELECT activity FROM user_history WHERE action='merge'")->fetchColumn();
check(str_contains($audit, 'test-admin') && !str_contains($audit, 'master-secret') && !str_contains($audit, 'slave-access'), 'Audit without credentials');
check((int)$db->query("SELECT COUNT(*) FROM user_history WHERE email='master@example.invalid'")->fetchColumn() === 2, 'Old and merge audit retained');

$db = fixture();
executeMerge($db, ['email' => 'slave']);
check($db->query('SELECT email FROM user')->fetchColumn() === 'slave@example.invalid', 'Slave email selected despite unique index');
check((int)$db->query("SELECT COUNT(*) FROM z2 WHERE email='slave@example.invalid'")->fetchColumn() === 2, 'Both identities follow selected email');
check($db->query("SELECT principal FROM adapter_credentials WHERE subject='user:11'")->fetchColumn() === 'slave@example.invalid', 'Master credential principal updated');
check((int)$db->query('SELECT COUNT(*) FROM adapter_sessions WHERE revoked_at IS NULL')->fetchColumn() === 0, 'Sessions revoked when email changes');

foreach (["UPDATE user SET id='501' WHERE uid=22", "UPDATE user SET id='0'", "UPDATE user SET protected_user=1 WHERE uid=22", "DELETE FROM user WHERE uid=22"] as $sql) {
    $db = fixture(); $db->exec($sql); $service = new MemberMerge($db);
    rejected(fn() => $service->pair(11, 22), 'Invalid pair/protection refused');
}
$db = fixture(); $service = new MemberMerge($db);
rejected(fn() => $service->pair(11, 11), 'Same UID refused');
$pair = $service->pair(11, 22);
rejected(fn() => $service->values($pair, ['email' => 'injected']), 'Invalid source refused');
$plan = $service->plan($pair, $service->values($pair, []));
$db->exec("UPDATE user SET firstname='Concurrent edit' WHERE uid=11");
rejected(fn() => $service->execute(11, 22, [], MemberMerge::fingerprint($pair), $plan, 'test'), 'Stale user preview refused');
check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 2, 'Stale refusal keeps both');
$pair = $service->pair(11, 22);
$db->exec("INSERT INTO z2 VALUES(3,'slave@example.invalid','new')");
rejected(fn() => $service->execute(11, 22, [], MemberMerge::fingerprint($pair), $plan, 'test'), 'Stale relation counts refused');

$db = fixture();
$db->exec("CREATE TRIGGER audit_failure BEFORE INSERT ON user_history WHEN NEW.action='merge' BEGIN SELECT RAISE(ABORT,'audit unavailable'); END;");
rejected(fn() => executeMerge($db), 'Audit failure aborts');
check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 2, 'Deleted slave restored on rollback');
check($db->query('SELECT member_uid FROM ticket')->fetchColumn() === 22, 'Related UID restored');
check($db->query('SELECT address FROM mailer')->fetchColumn() === 'slave@example.invalid', 'Mail address restored');
check((int)$db->query('SELECT COUNT(*) FROM adapter_credentials')->fetchColumn() === 2, 'Credentials restored');

$db = fixture();
$db->exec("CREATE UNIQUE INDEX newsletter_email ON newsletter(email);
INSERT INTO newsletter VALUES(2,'master@example.invalid',0)");
rejected(fn() => executeMerge($db), 'Unique related conflict aborts instead of losing rows');
check((int)$db->query('SELECT COUNT(*) FROM user')->fetchColumn() === 2, 'Unique conflict keeps slave');
check((int)$db->query('SELECT COUNT(*) FROM newsletter')->fetchColumn() === 2, 'Both newsletter states preserved');
check($db->query('SELECT email FROM z2 WHERE id=2')->fetchColumn() === 'slave@example.invalid', 'Earlier updates rolled back');

$db = fixture();
$db->exec("DROP INDEX IF EXISTS newsletter_email; DROP TABLE user_history");
rejected(fn() => executeMerge($db), 'Missing audit table refused');
echo "PASS: chosen field values, stable UID, deletion, local relations, credentials/session safety, audit, unique email, invalid pairs, protection, stale preview and full rollback. No production data or emails used.\n";
