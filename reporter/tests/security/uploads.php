<?php
// Isolated tests: do not bootstrap application, database, mail or production directories.
declare(strict_types=1);
function env(string $name, string $default=''): string { return $GLOBALS['testScanner'] ?? $default; }
require_once dirname(__DIR__,2).'/lib/upload_security.php';
$source = file_get_contents(dirname(__DIR__,2).'/epaper.php');
$start = strpos($source, 'function epZipEntryIsSafe');
$end = strpos($source, 'function epListServerZips', $start);
eval(substr($source,$start,$end-$start));
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
foreach (['probe.php','.htaccess','.user.ini','a.php.jpg','a/../b.js','/a.js','a\\b.js','a/.hidden/x.js','file.cgi','file.js.'] as $name) check(!epZipEntryIsSafe($name), 'reject '.$name);
foreach (['index.html','assets/main.js','assets/image.png','fonts/font.woff2','assets/'] as $name) check(epZipEntryIsSafe($name), 'allow '.$name);
$root=sys_get_temp_dir().'/upload-security-'.bin2hex(random_bytes(8));
mkdir($root);
try {
    foreach (['index.html'=>true,'probe.php'=>false,'.htaccess'=>false] as $name=>$expected) {
        $zip=new ZipArchive(); $zip->open($root.'/test.zip',ZipArchive::CREATE|ZipArchive::OVERWRITE);
        $zip->addFromString($name,'INERT TEST'); $zip->close();
        $out=$root.'/out'.bin2hex(random_bytes(4)); mkdir($out);
        $result=epExtractZip($root.'/test.zip',$out);
        check($result['ok']===$expected,'archive '.$name);
        check($expected || count(scandir($out))===2, 'rejected archive writes nothing');
    }
    $zip=new ZipArchive(); $zip->open($root.'/test.zip',ZipArchive::CREATE|ZipArchive::OVERWRITE);
    $zip->addFromString('link.txt','/tmp');
    $zip->setExternalAttributesName('link.txt',ZipArchive::OPSYS_UNIX,0120777<<16); $zip->close();
    mkdir($root.'/symlink');
    check(!epExtractZip($root.'/test.zip',$root.'/symlink')['ok'],'reject symlink archive');
    $zip=new ZipArchive(); $zip->open($root.'/test.zip',ZipArchive::CREATE|ZipArchive::OVERWRITE);
    $zip->addFromString('large.txt',str_repeat('A',2*1024*1024)); $zip->close();
    check(!epExtractZip($root.'/test.zip',$root.'/symlink')['ok'],'reject compression bomb');
    try { uploadValidate(['name'=>'fake.pdf','tmp_name'=>__FILE__,'error'=>UPLOAD_ERR_OK]); check(false,'HTTP upload required'); }
    catch (RuntimeException $e) { check($e->getMessage()==='Upload fehlgeschlagen.','reject non-upload file'); }
    // Synthetic scanner processes test integration status handling, not malware detection.
    foreach ([0,1,2] as $code) {
        $GLOBALS['testScanner']=$root.'/scanner';
        file_put_contents($GLOBALS['testScanner'], "#!/bin/sh\nexit $code\n");
        chmod($GLOBALS['testScanner'],0700);
        $accepted=true;
        try { uploadScan(__FILE__); } catch (RuntimeException $e) { $accepted=false; }
        check($accepted===($code===0),'scanner exit '.$code);
    }
    $GLOBALS['testScanner']=$root.'/missing-scanner';
    $accepted=true;
    try { uploadScan(__FILE__); } catch (RuntimeException $e) { $accepted=false; }
    check(!$accepted,'missing scanner fails closed');
    $csv=file_get_contents(dirname(__DIR__,2).'/manuelle_bestellung.php');
    check(str_contains($csv, "escHtml(r._errors.join('; '))"),'CSV errors escaped');
} finally {
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $f) $f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());
    rmdir($root);
}
