<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/dhs-address-consumers-' . bin2hex(random_bytes(8));
mkdir($dir, 0700);
mkdir($dir . '/lib', 0700);
$config = <<<'PHP'
<?php
function requireLogin(): void {}
function isAdmin(): bool { return true; }
function isBesteller(): bool { return false; }
function hasModule(string $module): bool { return true; }
function verifyCsrf(): bool { return getenv('ADDR_CSRF') !== 'fail'; }
function getDb(): PDO {
    $db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE user(uid INT,id TEXT,email TEXT,firstname TEXT,lastname TEXT,name TEXT,street TEXT,streetno TEXT,zipcode TEXT,city TEXT,country TEXT);
        INSERT INTO user VALUES(1,'42','fixture@example.invalid','Test','Member','','Testweg','12 A','01234','Teststadt','DE')");
    return $db;
}
$_SERVER['REQUEST_METHOD']='POST';
$_SESSION=[];
$_GET=['action'=>getenv('ADDR_ACTION') ?: 'validate_address'];
$_POST=['address'=>'Testweg','houseNumber'=>'12 A','postCode'=>'01234','city'=>'Teststadt','regionCode'=>'DE','format'=>getenv('ADDR_FORMAT') ?: ''];
PHP;
$core = <<<'PHP'
<?php
function addrJsonEncode(mixed $data): string { return json_encode($data, JSON_THROW_ON_ERROR); }
function addrDirectoryValidate(PDO $db,array $in): array {
    if ($in['address']!=='Testweg' || $in['postCode']!=='01234' || $in['city']!=='Teststadt' || $in['regionCode']!=='DE') {
        throw new RuntimeException('Canonical input mapping lost.');
    }
    return ['ok'=>true,'source'=>'address_database_records','status'=>'matched','corrected'=>$in];
}
function addrDirectoryValidateIntern(PDO $db,array $in): array {
    $checked=addrDirectoryValidate($db,$in);
    if (($in['houseNumber']??'')!=='12 A') throw new RuntimeException('House number mapping lost.');
    return ['ok'=>true,'status'=>'warning','protocol'=>[['level'=>'warning','message'=>'Unconfirmed fixture']],
        'corrected'=>['formatted'=>'Testweg 12 A']];
}
PHP;
file_put_contents($dir . '/config.php', $config);
file_put_contents($dir . '/lib/address_directory.php', $core);
foreach (['mailer.php','bc_member_lookup.php','lib/order_number_allocator.php'] as $file) {
    file_put_contents($dir . '/' . $file, '<?php');
}
copy($root . '/manuelle_bestellung.php', $dir . '/manuelle_bestellung.php');
copy($root . '/adressdaten.php', $dir . '/adressdaten.php');
$index = file_get_contents($root . '/index.php');
$handler = substr($index, strpos($index, 'function handleValidateAddress(): void'));
$handler = substr($handler, 0, strpos($handler, '// ---- Adresse aus Business Central'));
file_put_contents($dir . '/index-handler.php', '<?php require __DIR__."/config.php"; require __DIR__."/lib/address_directory.php"; ' . $handler . ' handleValidateAddress();');
$bc = file_get_contents($root . '/bc_contacts.php');
$handler = substr($bc, strpos($bc, "if ((\$_GET['ajax'] ?? '') === 'validate_address')"));
$handler = substr($handler, 0, strpos($handler, '// ── AJAX: markierte BC-Contacts'));
file_put_contents($dir . '/bc-handler.php', '<?php require __DIR__."/config.php"; require __DIR__."/lib/address_directory.php"; $_GET["ajax"]="validate_address"; ' . $handler);
$checks = 0;
try {
    foreach ([
        ['manuelle_bestellung.php','validate_address','',false],
        ['manuelle_bestellung.php','validate_address','inline',false],
        ['index-handler.php','validate_address','',false],
        ['bc-handler.php','validate_address','',false],
        ['adressdaten.php','batch','',false],
        ['manuelle_bestellung.php','validate_address','',true],
        ['index-handler.php','validate_address','',true],
        ['bc-handler.php','validate_address','',true],
        ['adressdaten.php','batch','',true],
        ['manuelle_bestellung.php','validate_address_intern','',false],
    ] as [$file,$action,$format,$csrfFail]) {
        putenv('ADDR_ACTION=' . $action);
        putenv('ADDR_FORMAT=' . $format);
        putenv('ADDR_CSRF=' . ($csrfFail ? 'fail' : 'ok'));
        $process = proc_open([PHP_BINARY,$dir . '/' . $file], [1=>['pipe','w'],2=>['pipe','w']], $pipes);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]);
        if (proc_close($process) !== 0 || $errors !== '') throw new RuntimeException($file . ': ' . $errors);
        $data = json_decode($output,true,512,JSON_THROW_ON_ERROR);
        if ($action === 'validate_address_intern') {
            if ($data['ok'] !== false || !str_contains($data['error'], 'entfernt')) throw new RuntimeException('Retired endpoint still active.');
        } elseif ($csrfFail) {
            if ($data['ok'] !== false) throw new RuntimeException('CSRF not rejected: ' . $file);
        } elseif ($action === 'batch') {
            if ($data['processed'] !== 1 || count($data['problems']) !== 1) throw new RuntimeException('Batch check not mapped.');
        } elseif ($data['ok'] !== true || ($format !== 'inline' && $data['source'] !== 'address_database_records')) {
            throw new RuntimeException('Consumer not routed to canonical directory: ' . $file);
        }
        $checks++;
    }
    foreach (['index.php','manuelle_bestellung.php','adressdaten.php','bc_contacts.php'] as $file) {
        $source = file_get_contents($root . '/' . $file);
        foreach (['validateAddressGoogle(', 'addrHttpPostJson(', '/av/api.php', "require_once __DIR__ . '/streetdir.php'"] as $oldPath) {
            if (str_contains($source,$oldPath)) throw new RuntimeException('Legacy source remains in ' . $file . ': ' . $oldPath);
        }
        $checks++;
    }
    echo "$checks actual address consumer handler checks passed; no external service calls.\n";
} finally {
    foreach (['ADDR_ACTION','ADDR_FORMAT','ADDR_CSRF'] as $name) putenv($name);
    foreach (['config.php','lib/address_directory.php','mailer.php','bc_member_lookup.php','lib/order_number_allocator.php',
        'manuelle_bestellung.php','adressdaten.php','index-handler.php','bc-handler.php'] as $file) unlink($dir . '/' . $file);
    rmdir($dir . '/lib');
    rmdir($dir);
}
