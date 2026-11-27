<?php
declare(strict_types=1);

/** Scan before storage/publication. Scanner failures must never release a file. */
function uploadScan(string $path): void {
    if (!function_exists('proc_open')) throw new RuntimeException('Dateiprüfung nicht verfügbar.');
    $scanner = function_exists('env') ? env('UPLOAD_SCANNER', '/usr/bin/clamscan') : '/usr/bin/clamscan';
    if (!is_file($scanner) || !is_executable($scanner)) throw new RuntimeException('Virenscanner nicht eingerichtet; Upload gesperrt.');
    $process = proc_open([$scanner, '--no-summary', '--', $path], [0=>['file','/dev/null','r'],1=>['file','/dev/null','w'],2=>['file','/dev/null','w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Dateiprüfung nicht verfügbar.');
    $deadline = microtime(true) + 60;
    do {
        $status = proc_get_status($process);
        if (!$status['running']) break;
        if (microtime(true) >= $deadline) {
            proc_terminate($process, 9); proc_close($process);
            throw new RuntimeException('Zeitlimit der Dateiprüfung überschritten.');
        }
        usleep(100000);
    } while (true);
    $exit = $status['exitcode'];
    proc_close($process);
    if ($exit !== 0) throw new RuntimeException($exit === 1 ? 'Datei wegen Schadsoftwareverdacht abgelehnt.' : 'Dateiprüfung fehlgeschlagen; Upload gesperrt.');
}

function uploadValidate(array $file): array {
    $path = $file['tmp_name'] ?? null;
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) throw new RuntimeException('Upload fehlgeschlagen.');
    $size = filesize($path);
    if ($size === false || $size < 1 || $size > 15 * 1024 * 1024) throw new RuntimeException('Datei leer oder größer als 15 MB.');
    $ext = strtolower(pathinfo((string)($file['name'] ?? ''), PATHINFO_EXTENSION));
    $types = [
        'jpg'=>['image/jpeg'], 'jpeg'=>['image/jpeg'], 'png'=>['image/png'], 'gif'=>['image/gif'], 'webp'=>['image/webp'],
        'pdf'=>['application/pdf'], 'txt'=>['text/plain'], 'csv'=>['text/plain','text/csv','application/csv'],
        'rtf'=>['text/rtf','application/rtf'],
        'doc'=>['application/msword','application/x-ole-storage','application/CDFV2'],
        'xls'=>['application/vnd.ms-excel','application/x-ole-storage','application/CDFV2'],
        'ppt'=>['application/vnd.ms-powerpoint','application/x-ole-storage','application/CDFV2'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        'pptx'=>['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
        'odt'=>['application/vnd.oasis.opendocument.text'], 'ods'=>['application/vnd.oasis.opendocument.spreadsheet'],
        'zip'=>['application/zip'],
    ];
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);
    if (!isset($types[$ext]) || !in_array($mime, $types[$ext], true)) throw new RuntimeException('Dateiinhalt und erlaubter Dateityp stimmen nicht überein.');
    if (str_starts_with($mime, 'image/') && @getimagesize($path) === false) throw new RuntimeException('Ungültige Bilddatei.');
    uploadScan($path);
    return ['extension'=>$ext,'size'=>$size,'mime'=>$mime];
}
