<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__, 2) . '/address_database_data.php';

$dsn = getenv('ADDRESS_DB_TEST_DSN');
if (!$dsn || !str_starts_with($dsn, 'mysql:') || str_contains($dsn, 'dbname=') ||
    (!str_contains($dsn, 'unix_socket=') && !preg_match('/host=(localhost|127\.0\.0\.1)(;|$)/', $dsn))) {
    fwrite(STDERR, "Lokalen ADDRESS_DB_TEST_DSN ohne dbname angeben; siehe docs/address-database.md.\n");
    exit(2);
}
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$db = new PDO($dsn, getenv('ADDRESS_DB_TEST_USER') ?: 'root', getenv('ADDRESS_DB_TEST_PASSWORD') ?: '', $options);
$schema = 'test_address_database_' . bin2hex(random_bytes(6));
$db->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->exec("USE `{$schema}`");
$checks = 0;
$config = ['read_base' => 'https://bc.example.invalid/api/companies(test)', 'timeouts' => ['connect' => 1, 'request' => 1]];
$source = $config['read_base'] . '/streetdirectories';
$bcTestEnv = [];

function env(string $key, string $default = ''): string
{
    global $bcTestEnv;
    return $bcTestEnv[$key] ?? $default;
}

function check(bool $condition, string $message): void
{
    global $checks;
    if (!$condition) throw new RuntimeException($message);
    $checks++;
}

function fails(callable $callback, string $reason): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        check(str_contains($e->getMessage(), $reason), 'Expected ' . $reason . ', got ' . $e->getMessage());
        return;
    }
    throw new RuntimeException('Missing expected error: ' . $reason);
}

function record(int $id, string $street = 'Teststraße'): array
{
    return [
        'systemId' => sprintf('00000000-0000-0000-0000-%012d', $id),
        'systemModifiedAt' => '2026-01-01T00:00:00.1234567Z',
        'postCode' => '01067', 'city' => 'Dresden', 'street' => $street,
        'countryCode' => 'DE', 'extraBcField' => 'unverändert',
    ];
}

function step(string $mode, array $rows, ?string $next = null, ?string $runId = null): array
{
    global $db, $config;
    return addrDbSyncStep($db, $mode, $config,
        static fn(string $url): array => ['httpCode' => 200, 'responseBody' => json_encode(
            ['value' => $rows] + ($next !== null ? ['@odata.nextLink' => $next] : []), JSON_THROW_ON_ERROR
        )], $runId);
}

function localCount(): int
{
    global $db;
    return (int)$db->query('SELECT COUNT(*) FROM address_database_records')->fetchColumn();
}

try {
    fails(fn() => bcBuildConfig(), 'Fehlende OAuth-Konfiguration');
    $bcTestEnv = ['OAUTH_TENANT_ID' => 'fixture-tenant', 'OAUTH_CLIENT_ID' => 'fixture-client', 'OAUTH_CLIENT_SECRET' => 'fixture-only'];
    $auth = bcBuildConfig();
    check($auth['read_base'] === BC_DEFAULT_READ_BASE, 'Shared client preserves default BC company URL');
    check($auth['oauth']['scope'] === 'https://api.businesscentral.dynamics.com/.default', 'Shared client preserves OAuth scope default');
    $fixtureEnv = tempnam(sys_get_temp_dir(), 'address_db_env_');
    try {
        file_put_contents($fixtureEnv, "OAUTH_CLIENT_ID='fixture-from-file'\nOAUTH_CLIENT_SECRET=\"fixture-secret\"\nBC_READ_BASE=https://bc.example.invalid/fallback\n");
        $bcTestEnv = ['OAUTH_TENANT_ID' => 'fixture-tenant', 'BC_ENV_PATH' => $fixtureEnv];
        $auth = bcBuildConfig();
        check($auth['oauth']['client_id'] === 'fixture-from-file' && $auth['oauth']['tenant_id'] === 'fixture-tenant', 'Shared OAuth fallback fills missing keys without replacing configured values');
        check($auth['read_base'] === 'https://bc.example.invalid/fallback', 'Shared fallback preserves configured BC read base');
    } finally {
        unlink($fixtureEnv);
    }
    $bcTestEnv = [];
    $now = strtotime('2026-10-19T12:00:00Z');
    check(addrDbDueMode([], $now) === 'full', 'First automatic run is full');
    $state = ['last_full_sync_at' => '2026-10-18 12:00:01', 'last_success_at' => '2026-10-19 11:00:01'];
    check(addrDbDueMode($state, $now) === null, 'Not due at 3599 seconds');
    $state['last_success_at'] = '2026-10-19 11:00:00';
    check(addrDbDueMode($state, $now) === 'delta', 'Delta due at exactly 3600 seconds');
    $state['last_full_sync_at'] = '2026-10-18 12:00:00';
    check(addrDbDueMode($state, $now) === 'full', 'Full takes priority at exactly 86400 seconds');
    $state['mode'] = 'delta';
    check(addrDbDueMode($state, $now) === 'delta', 'Pending run takes priority over due full');
    check(addrDbNormalizeRecord(record(1))['postal'] === '01067', 'Leading zero preserved');
    $foreign = record(1);
    $foreign['postCode'] = 'SW1A 1AA';
    $foreign['city'] = '';
    $foreign['street'] = '';
    check(addrDbNormalizeRecord($foreign)['postal'] === 'SW1A 1AA', 'No DE-only filtering or mandatory street');
    fails(fn() => addrDbNormalizeRecord(['systemId' => 'bad']), 'systemId');
    $bad = record(1);
    $bad['city'] = ['bad'];
    fails(fn() => addrDbNormalizeRecord($bad), 'Adressfeld');
    $bad = record(1);
    $bad['street'] = str_repeat('x', 256);
    fails(fn() => addrDbNormalizeRecord($bad), 'zu lang');
    foreach ([
        'https://evil.example/streetdirectories',
        'http://bc.example.invalid/api/companies(test)/streetdirectories',
        $source . '/other', 'https://user@bc.example.invalid/api/companies(test)/streetdirectories',
        $source . '#fragment', 'https://bc.example.invalid:444/api/companies(test)/streetdirectories',
    ] as $url) {
        fails(fn() => addrDbValidateUrl($url, $source), 'Folgeseiten');
    }
    addrDbValidateUrl($source . '?$skiptoken=abc', $source);

    addrDbEnsureSchema($db);
    $db->exec("CREATE TABLE bc_records (sentinel INT); INSERT INTO bc_records VALUES (42)");
    $db->exec("CREATE TABLE address_streets (sentinel INT); INSERT INTO address_streets VALUES (43)");
    fails(fn() => step('delta', []), 'Vollimport');
    fails(fn() => step('unknown', []), 'Unbekannter');
    $r = step('full', [record(1), record(2)], $source . '?page=2');
    $runId = $r['state']['run_id'];
    check(!$r['done'] && (int)$r['state']['fetched'] === 2, 'First page checkpoint saved');
    check(localCount() === 0, 'Incomplete initial full is not published');
    check((int)$db->query('SELECT COUNT(*) FROM address_database_staging')->fetchColumn() === 2, 'Full uses staging');
    fails(fn() => step('delta', []), 'anderer Sync');
    $r = step('full', [record(3)], null, $runId);
    check($r['done'] && localCount() === 3, 'Resumed full publishes all pages');
    check((int)$r['state']['inserted'] === 3 && !$r['state']['mode'], 'Full counters and completed state');
    check((int)$db->query('SELECT COUNT(*) FROM address_database_staging')->fetchColumn() === 0, 'Staging cleaned');
    check(abs(time() - strtotime($r['state']['watermark']) - 300) < 10, 'Watermark based on run start minus overlap, not record timestamp');
    $raw = json_decode($db->query('SELECT raw_json FROM address_database_records LIMIT 1')->fetchColumn(), true);
    check($raw['extraBcField'] === 'unverändert', 'All original BC fields retained');
    $r = addrDbSyncStep($db, 'full', $config, static function (): array {
        throw new RuntimeException('Completed client must not fetch again');
    }, $runId);
    check($r['done'], 'Another client completing same run does not start a new full');
    $r = addrDbSyncStep($db, 'auto', $config, static function (): array {
        throw new RuntimeException('Idle scheduler must not fetch');
    });
    check($r['idle'] && $r['done'], 'Automatic scheduler idle after full');

    $watermark = addrDbState($db)['watermark'];
    $captured = '';
    $r = addrDbSyncStep($db, 'delta', $config, static function (string $url) use (&$captured): array {
        $captured = $url;
        return ['httpCode' => 200, 'responseBody' => json_encode(['value' => [record(1, 'Neue Straße'), record(3), record(4)]])];
    });
    parse_str((string)parse_url($captured, PHP_URL_QUERY), $query);
    check($query['$filter'] === 'systemModifiedAt ge ' . $watermark, 'Inclusive delta filter uses exact persisted watermark');
    check($r['done'] && localCount() === 4, 'Delta adds without removing untouched IDs');
    check((int)$r['state']['inserted'] === 1 && (int)$r['state']['updated'] === 1, 'Delta counts inserts and changed stable identity');
    check($db->query("SELECT street FROM address_database_records WHERE system_id = '00000000-0000-0000-0000-000000000001'")->fetchColumn() === 'Neue Straße', 'Rename updates same BC ID');
    $r = step('delta', [record(1, 'Neue Straße'), record(3), record(4)]);
    check((int)$r['state']['inserted'] === 0 && (int)$r['state']['updated'] === 0, 'Overlap replay idempotent');
    $db->exec("UPDATE address_database_sync SET watermark = '2026-01-01T00:00:00Z'");
    $r = step('delta', [record(2, 'Delta Straße')], $source . '?delta-page=2');
    check(!$r['done'] && $r['state']['watermark'] === '2026-01-01T00:00:00Z', 'Partial delta preserves last successful watermark');
    check($db->query("SELECT street FROM address_database_records WHERE system_id = '00000000-0000-0000-0000-000000000002'")->fetchColumn() === 'Delta Straße', 'Delta publishes each committed page');
    $r = step('delta', [], null, $r['state']['run_id']);
    check($r['done'] && (int)$r['state']['updated'] === 1 && $r['state']['watermark'] !== '2026-01-01T00:00:00Z', 'Resumed delta retains counters and advances watermark only on completion');

    $db->exec("CREATE TRIGGER address_test_failure BEFORE INSERT ON address_database_records
        FOR EACH ROW BEGIN IF NEW.street = 'FAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test write failure'; END IF; END");
    $before = addrDbState($db)['watermark'];
    fails(fn() => step('delta', [record(5), record(6, 'FAIL')]), 'test write failure');
    check(localCount() === 4, 'DB failure rolls back all writes in page');
    check(addrDbState($db)['watermark'] === $before && (int)addrDbState($db)['fetched'] === 0, 'DB failure preserves cursor/counters/watermark');
    check(str_contains(addrDbState($db)['last_error'], 'test write failure'), 'Failure persisted');
    $db->exec('DROP TRIGGER address_test_failure');
    $r = step('delta', [record(5), record(6)]);
    check($r['done'] && localCount() === 6 && !$r['state']['last_error'], 'Failed delta resumes and clears error after success');

    $r = step('full', [record(1, 'Neue Straße')], $source . '?page=2');
    $cursor = $r['state']['next_link'];
    $before = $r['state']['watermark'];
    $invalid = [
        ['httpCode' => 503, 'responseBody' => 'unavailable'],
        ['httpCode' => 302, 'responseBody' => 'redirect'],
        ['httpCode' => 200, 'responseBody' => 'not json'],
        ['httpCode' => 200, 'responseBody' => '{"error":"not a collection"}'],
        ['httpCode' => 200, 'responseBody' => '{"value":{}}'],
        ['httpCode' => 200, 'responseBody' => '{"value":[{}]}'],
        ['httpCode' => 200, 'responseBody' => json_encode(['value' => [], '@odata.nextLink' => $cursor])],
        ['httpCode' => 200, 'responseBody' => '{"value":[],"@odata.nextLink":"https://evil.example/"}'],
    ];
    foreach ($invalid as $response) {
        $failed = false;
        try { addrDbSyncStep($db, 'full', $config, static fn(): array => $response); }
        catch (Throwable) { $failed = true; }
        check($failed, 'Invalid response fails explicitly');
        check(localCount() === 6, 'Failed full never prunes published data');
        check(addrDbState($db)['next_link'] === $cursor && addrDbState($db)['watermark'] === $before, 'Invalid response cannot advance checkpoint');
    }
    $other = new PDO($dsn, getenv('ADDRESS_DB_TEST_USER') ?: 'root', getenv('ADDRESS_DB_TEST_PASSWORD') ?: '', $options);
    $other->exec("USE `{$schema}`");
    $lock = substr('addrdb:' . hash('sha256', $schema), 0, 64);
    $stmt = $other->prepare('SELECT GET_LOCK(?, 0)');
    $stmt->execute([$lock]);
    check((int)$stmt->fetchColumn() === 1, 'Independent writer acquires same lock');
    $r = addrDbSyncStep($db, 'full', $config, static function (): array { throw new RuntimeException('Locked sync must not fetch'); });
    check($r['busy'] && !$r['done'], 'Concurrent CLI/UI writer returns busy without writes');
    $stmt = $other->prepare('SELECT RELEASE_LOCK(?)');
    $stmt->execute([$lock]);
    $db->exec("CREATE TRIGGER address_test_failure BEFORE INSERT ON address_database_records
        FOR EACH ROW BEGIN IF NEW.street = 'FAIL' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'test publish failure'; END IF; END");
    fails(fn() => step('full', [record(4, 'FAIL')]), 'test publish failure');
    check(localCount() === 6 && addrDbState($db)['next_link'] === $cursor, 'Publication failure rolls back deletions and final page checkpoint');
    check((int)$db->query('SELECT COUNT(*) FROM address_database_staging')->fetchColumn() === 1, 'Final staged page also rolls back on publication failure');
    $db->exec('DROP TRIGGER address_test_failure');
    $r = step('full', [record(4, 'Volländerung')]);
    check($r['done'] && localCount() === 2, 'Successful full removes IDs missing in BC only at completion');
    check((int)$r['state']['deleted'] === 4 && (int)$r['state']['updated'] === 1, 'Full reports exact delete/update counts');

    $r = step('full', [record(7)], $source . '?page=2');
    $oldRun = $r['state']['run_id'];
    $r = step('restart_full', [record(8)], $source . '?page=2');
    check(localCount() === 2 && $r['state']['run_id'] !== $oldRun, 'Restart discards only staged data and changes run identity');
    fails(fn() => step('full', [], null, $oldRun), 'zwischenzeitlich');
    $r = step('full', []);
    check(localCount() === 1 && (int)$r['state']['inserted'] === 1, 'Restarted full publishes no leftovers from prior staging');

    $restartId = bin2hex(random_bytes(16));
    $r = step('restart_full', [record(8)], $source . '?page=2', $restartId);
    check($r['state']['run_id'] === $restartId, 'Browser restart uses stable request identity');
    $r = addrDbSyncStep($db, 'restart_full', $config, static function (string $url) use ($source): array {
        check($url === $source . '?page=2', 'Lost restart response resumes committed cursor instead of restarting');
        return ['httpCode' => 200, 'responseBody' => json_encode(['value' => [record(9)]], JSON_THROW_ON_ERROR)];
    }, $restartId);
    check($r['done'] && localCount() === 2 && (int)$r['state']['fetched'] === 2, 'Retry preserves staged rows and counters');
    $r = addrDbSyncStep($db, 'restart_full', $config, static function (): array {
        throw new RuntimeException('Completed restart must not fetch again');
    }, $restartId);
    check($r['done'] && localCount() === 2, 'Retry after completion returns existing result');
    fails(fn() => step('restart_full', [], null, 'invalid'), 'Neustart-Lauf-ID');

    $config['read_base'] = 'https://bc.example.invalid/api/companies(other)';
    fails(fn() => step('delta', []), 'derselben BC-Quelle');
    $r = step('auto', []);
    check($r['idle'], 'Automatic mode waits for next scheduled run after source config change');
    $db->exec("UPDATE address_database_sync SET last_success_at = UTC_TIMESTAMP() - INTERVAL 1 HOUR");
    $r = step('auto', [record(9)], $config['read_base'] . '/streetdirectories?page=2');
    check($r['state']['mode'] === 'full', 'Due automatic run switches to full when source changes');
    $config['read_base'] = 'https://bc.example.invalid/api/companies(third)';
    fails(fn() => step('full', []), 'Quelle geändert');
    $r = step('restart_full', []);
    check($r['done'] && localCount() === 0, 'Valid empty full replaces old source only at completed restart');
    check((int)$db->query('SELECT sentinel FROM bc_records')->fetchColumn() === 42, 'Generic BC cache untouched');
    check((int)$db->query('SELECT sentinel FROM address_streets')->fetchColumn() === 43, 'KIS/CSV directory untouched');

    echo "{$checks} address database checks passed (real MySQL/MariaDB; no BC requests).\n";
} finally {
    $db->exec("DROP DATABASE `{$schema}`");
}
