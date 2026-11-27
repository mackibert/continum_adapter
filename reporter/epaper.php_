<?php
/**
 * ePaper-Verwaltung
 */
require_once __DIR__ . '/config.php';
requireModule('epaper');
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/lib/epaper_security.php';

try {
    $epDirs = epStorageDirectories(true);
    $ADMIN_DIR = $epDirs['admin'];
    $PUBLISH_DIR = $epDirs['published'];
} catch (RuntimeException $e) {
    error_log('ePaper storage: ' . $e->getMessage());
    http_response_code(503);
    exit('Privater ePaper-Speicher nicht verfügbar. Bitte EPAPER_STORAGE_DIR und Serverprotokoll prüfen.');
}

// ── Helpers ───────────────────────────────────────────────────

function epReadMeta(): array {
    global $ADMIN_DIR;
    $file = $ADMIN_DIR . '/_meta.json';
    if (!file_exists($file)) return ['active' => null, 'items' => []];
    $data = json_decode(file_get_contents($file), true);
    return is_array($data) ? $data : ['active' => null, 'items' => []];
}

function epWriteMeta(array $meta): void {
    global $ADMIN_DIR;
    file_put_contents($ADMIN_DIR . '/_meta.json',
        json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function epMakeSlug(string $name): string {
    $s = mb_strtolower($name, 'UTF-8');
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-') ?: 'epaper';
}

function epValidateSlug(string $slug): bool {
    return (bool) preg_match('/^[a-z0-9][a-z0-9\-]{0,80}$/', $slug);
}

function epHasContent(string $dir): bool {
    if (!is_dir($dir)) return false;
    foreach (new DirectoryIterator($dir) as $f) {
        if (!$f->isDot() && $f->getFilename() !== '_meta.json') return true;
    }
    return false;
}

function epDirInfo(string $dir): array {
    $count = 0; $size = 0;
    if (!is_dir($dir)) return compact('count', 'size');
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) { $count++; $size += $f->getSize(); }
    return compact('count', 'size');
}

function epListServerZips(): array {
    global $ADMIN_DIR;
    if (!is_dir($ADMIN_DIR) || !is_readable($ADMIN_DIR)) return [];
    $files = [];
    foreach (new DirectoryIterator($ADMIN_DIR) as $file) {
        if (!$file->isFile() || $file->isLink() || !$file->isReadable()) continue;
        if (strtolower($file->getExtension()) !== 'zip') continue;
        $files[] = ['name' => $file->getFilename(), 'size' => $file->getSize(), 'mtime' => $file->getMTime()];
    }
    usort($files, fn($a, $b) => $b['mtime'] <=> $a['mtime'] ?: strcasecmp($a['name'], $b['name']));
    return $files;
}

function epResolveServerZip(string $name): ?string {
    global $ADMIN_DIR;
    if ($name === '' || basename($name) !== $name || strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'zip') return null;
    $base = realpath($ADMIN_DIR);
    $path = realpath($ADMIN_DIR . '/' . $name);
    if ($base === false || $path === false || dirname($path) !== $base || !is_file($path) || is_link($ADMIN_DIR . '/' . $name) || !is_readable($path)) return null;
    $max = max(1, (int) env('EPAPER_SERVER_ZIP_MAX_BYTES', '2147483648'));
    return filesize($path) <= $max ? $path : null;
}

function epInstallZip(string $zipPath, string $slug, ?callable $progress = null): array {
    global $ADMIN_DIR;
    $targetDir = $ADMIN_DIR . '/' . $slug;
    if (!epValidateSlug($slug) || !is_dir($targetDir) || is_link($targetDir)) return ['ok' => false, 'error' => 'ePaper-Verzeichnis nicht gefunden oder unzulässig.'];
    $suffix = bin2hex(random_bytes(8));
    $tempDir = $ADMIN_DIR . '/.' . $slug . '-import-' . $suffix;
    if (!mkdir($tempDir, 0700, true)) return ['ok' => false, 'error' => 'Temporäres Importverzeichnis konnte nicht angelegt werden.'];
    try {
        if ($progress) $progress(64, 'extract', 'ZIP wird entpackt ...');
        $result = epExtractZip($zipPath, $tempDir);
        if (!$result['ok']) return $result;

        if ($progress) $progress(78, 'cleanup', 'Temporäre Dateien werden bereinigt ...');
        $macosx = $tempDir . '/__MACOSX';
        if (is_dir($macosx)) epDeleteDir($macosx);
        if (!epHasContent($tempDir)) return ['ok' => false, 'error' => 'Das ZIP enthält keinen verwendbaren Inhalt.'];

        if ($progress) $progress(86, 'clear_target', 'Zielverzeichnis wird vorbereitet ...');
        epClearDir($targetDir);

        if ($progress) $progress(92, 'copy', 'Dateien werden ins ePaper-Verzeichnis kopiert ...');
        epCopyDir($tempDir, $targetDir);

        if ($progress) $progress(95, 'finalize', 'Import wird abgeschlossen ...');
        return $result;
    } catch (RuntimeException $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    } finally {
        if (is_dir($tempDir)) epDeleteDir($tempDir);
    }
}

function epFormatSize(int $bytes): string {
    if ($bytes < 1024)    return $bytes . ' B';
    if ($bytes < 1048576) return round($bytes / 1024, 1) . ' KB';
    return round($bytes / 1048576, 1) . ' MB';
}

function epCopyDir(string $src, string $dst): void {
    if (is_link($src) || is_link($dst)) throw new RuntimeException('Verlinkte ePaper-Pfade sind unzulässig.');
    if (!is_dir($dst) && !mkdir($dst, 0700, true)) throw new RuntimeException('ePaper-Verzeichnis nicht anlegbar.');
    foreach (new DirectoryIterator($src) as $f) {
        if ($f->isDot() || $f->getFilename() === '_meta.json') continue;
        $s = $src . '/' . $f->getFilename();
        $d = $dst . '/' . $f->getFilename();
        if ($f->isLink()) throw new RuntimeException('Verlinkte ePaper-Dateien sind unzulässig.');
        if ($f->isDir()) {
            epCopyDir($s, $d);
        } elseif (!copy($s, $d) || !chmod($d, 0600)) {
            throw new RuntimeException('ePaper-Datei nicht kopierbar.');
        }
    }
}

function epDeleteDir(string $dir): void {
    if (is_link($dir)) {
        if (!unlink($dir)) throw new RuntimeException('ePaper-Verknüpfung nicht löschbar.');
        return;
    }
    if (!is_dir($dir)) return;
    foreach (new DirectoryIterator($dir) as $f) {
        if ($f->isDot()) continue;
        $p = $dir . '/' . $f->getFilename();
        if ($f->isDir() && !$f->isLink()) {
            epDeleteDir($p);
        } elseif (!unlink($p)) {
            throw new RuntimeException('ePaper-Datei nicht löschbar.');
        }
    }
    if (!rmdir($dir)) throw new RuntimeException('ePaper-Verzeichnis nicht löschbar.');
}

function epListDirs(string $baseDir, string $rel = '', int $depth = 0): array {
    if ($depth > 5) return [];
    $abs = $baseDir . ($rel !== '' ? '/' . $rel : '');
    if (!is_dir($abs)) return [];
    $dirs = [];
    foreach (new DirectoryIterator($abs) as $f) {
        if (!$f->isDir() || $f->isDot() || $f->isLink()) continue;
        $name = $f->getFilename();
        if ($name[0] === '.' || $name === '__MACOSX') continue;
        $child = $rel !== '' ? $rel . '/' . $name : $name;
        $dirs[] = $child;
        foreach (epListDirs($baseDir, $child, $depth + 1) as $sub) $dirs[] = $sub;
    }
    sort($dirs);
    return $dirs;
}

function epClearDir(string $dir): void {
    if (is_link($dir)) throw new RuntimeException('Verlinktes ePaper-Ziel ist unzulässig.');
    if (!is_dir($dir)) {
        if (!mkdir($dir, 0700, true)) throw new RuntimeException('ePaper-Ziel nicht anlegbar.');
        return;
    }
    foreach (new DirectoryIterator($dir) as $f) {
        if ($f->isDot()) continue;
        $p = $dir . '/' . $f->getFilename();
        if ($f->isDir() && !$f->isLink()) {
            epDeleteDir($p);
        } elseif (!unlink($p)) {
            throw new RuntimeException('ePaper-Datei nicht löschbar.');
        }
    }
}

function epUploadStatusDir(): string {
    return __DIR__ . '/data/epaper_upload_status';
}

function epUploadStatusPath(string $uploadId): ?string {
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) return null;
    $dir = epUploadStatusDir();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir . '/' . $uploadId . '.json';
}

function epWriteUploadStatus(string $uploadId, array $status): void {
    $path = epUploadStatusPath($uploadId);
    if ($path === null) return;
    $status['updated_at'] = date('c');
    @file_put_contents($path, json_encode($status, JSON_UNESCAPED_UNICODE));
}

function epReadUploadStatus(string $uploadId): ?array {
    $path = epUploadStatusPath($uploadId);
    if ($path === null || !is_file($path)) return null;
    $raw = @file_get_contents($path);
    if ($raw === false) return null;
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

function epUploadChunkDir(): string {
    return __DIR__ . '/data/epaper_upload_chunks';
}

function epUploadChunkPath(string $uploadId): ?string {
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) return null;
    $dir = epUploadChunkDir();
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    return $dir . '/' . $uploadId . '.part';
}

function epCleanupUploadChunk(string $uploadId): void {
    $path = epUploadChunkPath($uploadId);
    if ($path !== null && is_file($path)) {
        @unlink($path);
    }
}

// ── Routing ───────────────────────────────────────────────────

$action = $_GET['action'] ?? 'view';

if ($action === 'store'    && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpStore();    exit; }
if ($action === 'upload'   && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpUpload();   exit; }
if ($action === 'upload_chunk' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpUploadChunk(); exit; }
if ($action === 'upload_finalize' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpUploadFinalize(); exit; }
if ($action === 'upload_status' && $_SERVER['REQUEST_METHOD'] === 'GET') { handleEpUploadStatus(); exit; }
if ($action === 'server_zip' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpServerZip(); exit; }
if ($action === 'set_root' && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpSetRoot();  exit; }
if ($action === 'publish'  && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpPublish();  exit; }
if ($action === 'delete'   && $_SERVER['REQUEST_METHOD'] === 'POST') { handleEpDelete();   exit; }

renderEpPage($_GET['id'] ?? null);

// ── Handler: Anlegen ─────────────────────────────────────────

function handleEpStore(): void {
    global $ADMIN_DIR;
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $name = trim($_POST['name'] ?? '');
    if ($name === '') {
        setFlash('danger', 'Name darf nicht leer sein.');
        header('Location: epaper.php'); exit;
    }

    $meta = epReadMeta();
    $slug = epMakeSlug($name);
    $base = $slug; $i = 2;
    while (isset($meta['items'][$slug])) $slug = $base . '-' . $i++;

    $dir = $ADMIN_DIR . '/' . $slug;
    if (!mkdir($dir, 0700, true)) {
        setFlash('danger', 'Verzeichnis konnte nicht angelegt werden.');
        header('Location: epaper.php'); exit;
    }

    $meta['items'][$slug] = [
        'name'        => $name,
        'slug'        => $slug,
        'created'     => date('Y-m-d H:i:s'),
        'upload_date' => null,
    ];
    epWriteMeta($meta);

    header('Location: epaper.php?id=' . urlencode($slug)); exit;
}

// ── Handler: ZIP-Upload (AJAX) ────────────────────────────────

function handleEpUpload(): void {
    global $ADMIN_DIR;
    ob_start();
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        if (ob_get_length() !== false && ob_get_length() > 0) {
            ob_clean();
        }
        echo json_encode($payload);
        exit;
    };

    $uploadId = trim((string) ($_POST['upload_id'] ?? ''));
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
        $respond(['ok' => false, 'error' => 'Ungültige Upload-ID.']);
    }
    epWriteUploadStatus($uploadId, [
        'state' => 'processing',
        'percent' => 5,
        'step' => 'init',
        'message' => 'Upload initialisiert ...',
    ]);

    if (($_POST['csrf_token'] ?? '') !== ($_SESSION['csrf_token'] ?? '')) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'csrf',
            'message' => 'Ungültiger CSRF-Token.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültiger CSRF-Token.']);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        // Session-Lock freigeben, damit paralleles Polling möglich ist.
        session_write_close();
    }

    $slug = $_POST['slug'] ?? '';
    if (!epValidateSlug($slug)) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'slug',
            'message' => 'Ungültige ID.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültige ID.']);
    }

    $targetDir = $ADMIN_DIR . '/' . $slug;
    if (!is_dir($targetDir)) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'target',
            'message' => 'Verzeichnis nicht gefunden.',
        ]);
        $respond(['ok' => false, 'error' => 'Verzeichnis nicht gefunden.']);
    }

    $file = $_FILES['zip'] ?? null;
    if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
        $msg = match($file['error'] ?? -1) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Datei überschreitet die maximale Upload-Größe.',
            UPLOAD_ERR_NO_FILE  => 'Keine Datei übermittelt.',
            default             => 'Upload fehlgeschlagen (Code ' . ($file['error'] ?? -1) . ').',
        };
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'file',
            'message' => $msg,
        ]);
        $respond(['ok' => false, 'error' => $msg]);
    }

    // Dateiendung prüfen (kein finfo nötig)
    if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'zip') {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'ext',
            'message' => 'Nur ZIP-Dateien erlaubt.',
        ]);
        $respond(['ok' => false, 'error' => 'Nur ZIP-Dateien erlaubt.']);
    }

    epWriteUploadStatus($uploadId, [
        'state' => 'processing',
        'percent' => 55,
        'step' => 'validate',
        'message' => 'ZIP wird geprüft ...',
    ]);

    $result = epInstallZip($file['tmp_name'], $slug, function (int $percent, string $step, string $message) use ($uploadId): void {
        epWriteUploadStatus($uploadId, [
            'state' => 'processing',
            'percent' => $percent,
            'step' => $step,
            'message' => $message,
        ]);
    });

    if (!$result['ok']) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'install',
            'message' => (string) $result['error'],
        ]);
        $respond(['ok' => false, 'error' => $result['error']]);
    }

    epWriteUploadStatus($uploadId, [
        'state' => 'processing',
        'percent' => 96,
        'step' => 'meta',
        'message' => 'Metadaten werden aktualisiert ...',
    ]);

    $meta = epReadMeta();
    if (isset($meta['items'][$slug])) {
        $meta['items'][$slug]['upload_date'] = date('Y-m-d H:i:s');
        $meta['items'][$slug]['source_type'] = 'upload';
        unset($meta['items'][$slug]['source_zip']);
        epWriteMeta($meta);
    }

    epWriteUploadStatus($uploadId, [
        'state' => 'done',
        'percent' => 100,
        'step' => 'done',
        'message' => 'Upload und Verarbeitung abgeschlossen.',
    ]);

    $respond(['ok' => true, 'files' => $result['files']]);
}

function handleEpUploadStatus(): void {
    ob_start();
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        if (ob_get_length() !== false && ob_get_length() > 0) {
            ob_clean();
        }
        echo json_encode($payload);
        exit;
    };

    $uploadId = trim((string) ($_GET['upload_id'] ?? ''));
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
        $respond(['ok' => false, 'error' => 'Ungültige Upload-ID.']);
    }
    $status = epReadUploadStatus($uploadId);
    if ($status === null) {
        $respond(['ok' => false, 'error' => 'Kein Status gefunden.']);
    }
    $respond(['ok' => true, 'status' => $status]);
}

function handleEpUploadChunk(): void {
    ob_start();
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        if (ob_get_length() !== false && ob_get_length() > 0) {
            ob_clean();
        }
        echo json_encode($payload);
        exit;
    };

    $uploadId = trim((string) ($_POST['upload_id'] ?? $_GET['upload_id'] ?? ''));
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
        $respond(['ok' => false, 'error' => 'Ungültige Upload-ID.']);
    }

    $csrfIncoming = (string) ($_POST['csrf_token'] ?? $_GET['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrfIncoming !== (string) ($_SESSION['csrf_token'] ?? '')) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'csrf',
            'message' => 'Ungültiger CSRF-Token.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültiger CSRF-Token.']);
    }

    $slug = trim((string) ($_POST['slug'] ?? $_GET['slug'] ?? ''));
    if (!epValidateSlug($slug)) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'slug',
            'message' => 'Ungültige ID.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültige ID.']);
    }

    $chunkIndex = (int) ($_POST['chunk_index'] ?? $_GET['chunk_index'] ?? -1);
    $chunkTotal = (int) ($_POST['chunk_total'] ?? $_GET['chunk_total'] ?? 0);
    if ($chunkIndex < 0 || $chunkTotal < 1 || $chunkIndex >= $chunkTotal) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'chunk',
            'message' => 'Ungültige Chunk-Parameter.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültige Chunk-Parameter.']);
    }

    $target = epUploadChunkPath($uploadId);
    if ($target === null) {
        $respond(['ok' => false, 'error' => 'Ungültige Upload-ID.']);
    }

    if ($chunkIndex === 0 && is_file($target)) {
        @unlink($target);
    }

    $payload = '';
    $chunk = $_FILES['chunk'] ?? null;
    if ($chunk && ($chunk['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && !empty($chunk['tmp_name'])) {
        $payload = (string) @file_get_contents((string) $chunk['tmp_name']);
    } else {
        $raw = @file_get_contents('php://input', false, null, 0, 8*1024*1024+1);
        $payload = is_string($raw) ? $raw : '';
    }

    if ($payload === false) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'chunk_read',
            'message' => 'Chunk-Daten konnten nicht gelesen werden.',
        ]);
        $respond(['ok' => false, 'error' => 'Chunk-Daten konnten nicht gelesen werden.']);
    }

    if ($payload === '') {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'chunk_empty',
            'message' => 'Leerer Chunk empfangen.',
        ]);
        $respond(['ok' => false, 'error' => 'Leerer Chunk empfangen.']);
    }

    if (strlen($payload) > 8*1024*1024 || (is_file($target) ? filesize($target) : 0) + strlen($payload) > 2*1024*1024*1024) {
        $respond(['ok'=>false,'error'=>'Upload-Größenlimit überschritten.']);
    }
    if (@file_put_contents($target, $payload, FILE_APPEND | LOCK_EX) === false) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'chunk_write',
            'message' => 'Chunk konnte nicht gespeichert werden.',
        ]);
        $respond(['ok' => false, 'error' => 'Chunk konnte nicht gespeichert werden.']);
    }

    $phasePercent = 5 + (int) floor((($chunkIndex + 1) / $chunkTotal) * 45);
    epWriteUploadStatus($uploadId, [
        'state' => 'processing',
        'percent' => min(50, $phasePercent),
        'step' => 'uploading',
        'message' => 'Dateiübertragung: Teil ' . ($chunkIndex + 1) . ' von ' . $chunkTotal,
    ]);

    $respond([
        'ok' => true,
        'chunk_index' => $chunkIndex,
        'chunk_total' => $chunkTotal,
        'received_bytes' => (int) (is_file($target) ? filesize($target) : 0),
    ]);
}

function handleEpUploadFinalize(): void {
    global $ADMIN_DIR;
    ob_start();
    header('Content-Type: application/json; charset=utf-8');
    $respond = static function (array $payload): void {
        if (ob_get_length() !== false && ob_get_length() > 0) {
            ob_clean();
        }
        echo json_encode($payload);
        exit;
    };

    $uploadId = trim((string) ($_POST['upload_id'] ?? ''));
    if (!preg_match('/^[a-zA-Z0-9_-]{8,64}$/', $uploadId)) {
        $respond(['ok' => false, 'error' => 'Ungültige Upload-ID.']);
    }

    if (($_POST['csrf_token'] ?? '') !== ($_SESSION['csrf_token'] ?? '')) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'csrf',
            'message' => 'Ungültiger CSRF-Token.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültiger CSRF-Token.']);
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }

    $slug = trim((string) ($_POST['slug'] ?? ''));
    if (!epValidateSlug($slug)) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'slug',
            'message' => 'Ungültige ID.',
        ]);
        $respond(['ok' => false, 'error' => 'Ungültige ID.']);
    }

    $targetDir = $ADMIN_DIR . '/' . $slug;
    if (!is_dir($targetDir)) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'target',
            'message' => 'Verzeichnis nicht gefunden.',
        ]);
        $respond(['ok' => false, 'error' => 'Verzeichnis nicht gefunden.']);
    }

    $originalName = trim((string) ($_POST['original_name'] ?? 'upload.zip'));
    if (strtolower(pathinfo($originalName, PATHINFO_EXTENSION)) !== 'zip') {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'ext',
            'message' => 'Nur ZIP-Dateien erlaubt.',
        ]);
        $respond(['ok' => false, 'error' => 'Nur ZIP-Dateien erlaubt.']);
    }

    $chunkPath = epUploadChunkPath($uploadId);
    if ($chunkPath === null || !is_file($chunkPath) || !is_readable($chunkPath) || filesize($chunkPath) < 1) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'chunk_missing',
            'message' => 'Zusammengebaute Upload-Datei fehlt.',
        ]);
        $respond(['ok' => false, 'error' => 'Upload-Datei konnte nicht verarbeitet werden.']);
    }

    epWriteUploadStatus($uploadId, [
        'state' => 'processing',
        'percent' => 90,
        'step' => 'validate',
        'message' => 'ZIP wird geprüft ...',
    ]);

    $result = epInstallZip($chunkPath, $slug, function (int $percent, string $step, string $message) use ($uploadId): void {
        $mapped = max(90, min(99, $percent));
        epWriteUploadStatus($uploadId, [
            'state' => 'processing',
            'percent' => $mapped,
            'step' => $step,
            'message' => $message,
        ]);
    });

    epCleanupUploadChunk($uploadId);

    if (!$result['ok']) {
        epWriteUploadStatus($uploadId, [
            'state' => 'error',
            'percent' => 100,
            'step' => 'install',
            'message' => (string) $result['error'],
        ]);
        $respond(['ok' => false, 'error' => $result['error']]);
    }

    $meta = epReadMeta();
    if (isset($meta['items'][$slug])) {
        $meta['items'][$slug]['upload_date'] = date('Y-m-d H:i:s');
        $meta['items'][$slug]['source_type'] = 'upload';
        unset($meta['items'][$slug]['source_zip']);
        epWriteMeta($meta);
    }

    epWriteUploadStatus($uploadId, [
        'state' => 'done',
        'percent' => 100,
        'step' => 'done',
        'message' => 'Upload und Verarbeitung abgeschlossen.',
    ]);

    $respond(['ok' => true, 'files' => $result['files']]);
}

// ── Handler: ZIP aus dem Server-Verzeichnis ──────────────────

function handleEpServerZip(): void {
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $slug = trim((string) ($_POST['slug'] ?? ''));
    $name = trim((string) ($_POST['server_zip'] ?? ''));
    if (!epValidateSlug($slug)) {
        setFlash('danger', 'Ungültige ePaper-ID.');
        header('Location: epaper.php'); exit;
    }
    $path = epResolveServerZip($name);
    if ($path === null) {
        setFlash('danger', 'Die ausgewählte Server-ZIP-Datei ist nicht vorhanden, nicht lesbar oder unzulässig.');
        header('Location: epaper.php?id=' . urlencode($slug)); exit;
    }
    $result = epInstallZip($path, $slug);
    if (!$result['ok']) {
        setFlash('danger', 'Server-ZIP konnte nicht importiert werden: ' . $result['error']);
        header('Location: epaper.php?id=' . urlencode($slug)); exit;
    }
    $meta = epReadMeta();
    if (isset($meta['items'][$slug])) {
        $meta['items'][$slug]['upload_date'] = date('Y-m-d H:i:s');
        $meta['items'][$slug]['source_type'] = 'server';
        $meta['items'][$slug]['source_zip'] = $name;
        epWriteMeta($meta);
    }
    setFlash('success', 'Server-ZIP „' . $name . '“ wurde importiert (' . (int) $result['files'] . ' Dateien).');
    header('Location: epaper.php?id=' . urlencode($slug)); exit;
}

// ── Handler: Wurzelverzeichnis setzen ─────────────────────────

function handleEpSetRoot(): void {
    global $ADMIN_DIR;
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $slug   = trim($_POST['slug']   ?? '');
    $subdir = trim($_POST['subdir'] ?? '');

    if (!epValidateSlug($slug)) {
        setFlash('danger', 'Ungültige ID.');
        header('Location: epaper.php'); exit;
    }

    if ($subdir !== '') {
        if (!epZipEntryIsSafe($subdir . '/') || !epValidateTree($ADMIN_DIR . '/' . $slug)
            || !is_dir($ADMIN_DIR . '/' . $slug . '/' . $subdir)) {
            setFlash('danger', 'Ungültiges Unterverzeichnis.');
            header('Location: epaper.php?id=' . urlencode($slug)); exit;
        }
    }

    $meta = epReadMeta();
    if (isset($meta['items'][$slug])) {
        $meta['items'][$slug]['root_subdir'] = $subdir;
        epWriteMeta($meta);
    }
    header('Location: epaper.php?id=' . urlencode($slug)); exit;
}

// ── Handler: Freigabe ─────────────────────────────────────────

function handleEpPublish(): void {
    global $ADMIN_DIR, $PUBLISH_DIR;
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $slug = trim($_POST['slug'] ?? '');
    if (!epValidateSlug($slug)) {
        setFlash('danger', 'Ungültige ID.');
        header('Location: epaper.php'); exit;
    }

    $meta   = epReadMeta();
    $subdir = $meta['items'][$slug]['root_subdir'] ?? '';
    if (($subdir !== '' && !epZipEntryIsSafe($subdir . '/')) || !epValidateTree($ADMIN_DIR . '/' . $slug)) {
        setFlash('danger', 'Inhalt enthält unzulässige Dateien oder Pfade; Veröffentlichung gesperrt.');
        header('Location: epaper.php'); exit;
    }
    $srcDir = $ADMIN_DIR . '/' . $slug . ($subdir !== '' ? '/' . $subdir : '');

    if (!is_dir($srcDir) || !epHasContent($srcDir)) {
        setFlash('danger', 'Kein Inhalt im gewählten Verzeichnis vorhanden.');
        header('Location: epaper.php?id=' . urlencode($slug)); exit;
    }

    try {
        epClearDir($PUBLISH_DIR);
        epCopyDir($srcDir, $PUBLISH_DIR);
    } catch (RuntimeException $e) {
        error_log('ePaper publish: ' . $e->getMessage());
        setFlash('danger', 'Veröffentlichung fehlgeschlagen: ' . $e->getMessage());
        header('Location: epaper.php'); exit;
    }

    $meta['active'] = $slug;
    epWriteMeta($meta);

    setFlash('success', 'ePaper „' . ($meta['items'][$slug]['name'] ?? $slug) . '" wurde freigegeben und ist jetzt öffentlich aktiv.');
    header('Location: epaper.php?id=' . urlencode($slug)); exit;
}

// ── Handler: Löschen ──────────────────────────────────────────

function handleEpDelete(): void {
    global $ADMIN_DIR;
    if (!verifyCsrf()) { http_response_code(403); exit('CSRF'); }
    $slug = trim($_POST['slug'] ?? '');
    if (!epValidateSlug($slug)) {
        setFlash('danger', 'Ungültige ID.');
        header('Location: epaper.php'); exit;
    }

    $dir = $ADMIN_DIR . '/' . $slug;
    if (is_dir($dir)) epDeleteDir($dir);

    $meta = epReadMeta();
    unset($meta['items'][$slug]);
    if (($meta['active'] ?? null) === $slug) $meta['active'] = null;
    epWriteMeta($meta);

    setFlash('success', 'ePaper wurde gelöscht.');
    header('Location: epaper.php'); exit;
}

// ── Render ────────────────────────────────────────────────────

function renderEpPage(?string $currentId): void {
    global $ADMIN_DIR, $PUBLISH_DIR;

    $meta   = epReadMeta();
    $items  = $meta['items'] ?? [];
    $active = $meta['active'] ?? null;
    $serverZips = epListServerZips();

    // Neueste zuerst
    uasort($items, fn($a, $b) => strcmp($b['created'] ?? '', $a['created'] ?? ''));

    // Aktuelles Item bestimmen
    $current = null;
    if ($currentId && isset($items[$currentId])) {
        $current = $items[$currentId];
    } elseif (!empty($items)) {
        reset($items);
        $current   = current($items);
        $currentId = key($items);
    }

    layoutStart('ePaper-Verwaltung', 'epaper', 'epaper');
    $csrf = csrfToken();
    ?>

<style>
.ep-wrap { display: grid; grid-template-columns: 260px 1fr; min-height: 76vh; background:#fff; border:1px solid #e9ecef; border-radius:10px; overflow:hidden; box-shadow:0 1px 4px rgba(0,0,0,.04); }
.ep-nav { border-right:1px solid #e9ecef; display:flex; flex-direction:column; background:#f8f9fb; }
.ep-nav-head { padding:.85rem 1.1rem; border-bottom:1px solid #e9ecef; display:flex; align-items:center; justify-content:space-between; }
.ep-nav-label { font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.08em; color:#9ca3af; }
.ep-nav-list { flex:1; overflow-y:auto; }
.ep-nav-item { display:block; padding:.7rem 1.1rem; border-bottom:1px solid #f0f1f3; text-decoration:none; color:#1a1d23; border-left:3px solid transparent; transition:background .1s; }
.ep-nav-item:hover { background:#eef0f4; color:#1a1d23; text-decoration:none; }
.ep-nav-item.active { background:#fef2f4; border-left-color:#C8001A; }
.ep-nav-item-name { font-weight:600; font-size:.88rem; line-height:1.3; }
.ep-nav-item-meta { font-size:.73rem; color:#9ca3af; margin-top:.15rem; }
.ep-content { padding:1.75rem 2rem; overflow:auto; }
.ep-empty { display:flex; flex-direction:column; align-items:center; justify-content:center; height:100%; min-height:360px; gap:.75rem; color:#9ca3af; text-align:center; }
.ep-badge-on  { font-size:.7rem; font-weight:700; background:#dcfce7; color:#16a34a; border-radius:20px; padding:.15rem .55rem; white-space:nowrap; }
.ep-badge-off { font-size:.7rem; font-weight:700; background:#f3f4f6; color:#6b7280;  border-radius:20px; padding:.15rem .55rem; white-space:nowrap; }
.ep-info-grid { display:grid; grid-template-columns:auto 1fr; gap:.3rem 1.25rem; align-items:baseline; font-size:.9rem; }
.ep-info-lbl { font-size:.75rem; font-weight:600; color:#6b7280; text-transform:uppercase; letter-spacing:.05em; white-space:nowrap; }
.ep-dropzone { border:2px dashed #d1d5db; border-radius:10px; padding:2.25rem 1.5rem; text-align:center; cursor:pointer; transition:border-color .15s, background .15s; color:#6b7280; user-select:none; }
.ep-dropzone:hover, .ep-dropzone.drag-over { border-color:#C8001A; background:rgba(200,0,26,.03); color:#C8001A; }
.ep-dropzone.uploaded { border-color:#16a34a; background:rgba(22,163,74,.04); color:#16a34a; }
.ep-upload-meta { font-size:.8rem; color:#6b7280; text-align:center; min-height:1.2rem; }
.ep-dir-list { max-height:260px; overflow-y:auto; }
.ep-dir-item { display:flex; align-items:center; gap:.65rem; padding:.55rem 1.1rem; border-bottom:1px solid #f3f4f6; cursor:pointer; transition:background .1s; font-size:.875rem; color:#1a1d23; width:100%; }
.ep-dir-item:last-child { border-bottom:none; }
.ep-dir-item:hover { background:#f8f9fb; }
.ep-dir-item.selected { background:#fef2f4; }
.ep-dir-item input[type=radio] { flex-shrink:0; accent-color:#C8001A; width:15px; height:15px; cursor:pointer; }
.ep-dir-icon { color:#ca8a04; font-size:.95rem; flex-shrink:0; }
.ep-dir-item.selected .ep-dir-icon { color:#C8001A; }
.ep-dir-path { flex:1; font-family:monospace; font-size:.82rem; word-break:break-all; }
.ep-dir-hint { font-size:.7rem; font-weight:700; background:#dcfce7; color:#16a34a; border-radius:10px; padding:.1rem .45rem; white-space:nowrap; flex-shrink:0; }
</style>

<div class="ep-wrap">

    <!-- ── Linke Navigation ── -->
    <div class="ep-nav">
        <div class="ep-nav-head">
            <span class="ep-nav-label">Versionen</span>
            <button class="btn btn-primary btn-sm" style="font-size:.78rem;padding:.28rem .65rem;"
                    data-bs-toggle="modal" data-bs-target="#createModal">
                <i class="bi bi-plus-lg me-1"></i>Anlegen
            </button>
        </div>
        <div class="ep-nav-list">
            <?php if (empty($items)): ?>
                <p class="text-muted text-center p-4 mb-0" style="font-size:.82rem;">Noch keine ePaper.</p>
            <?php else: ?>
                <?php foreach ($items as $slug => $item): ?>
                <a href="epaper.php?id=<?= urlencode($slug) ?>"
                   class="ep-nav-item <?= $currentId === $slug ? 'active' : '' ?>">
                    <div class="d-flex justify-content-between align-items-start gap-2">
                        <div class="min-width-0">
                            <div class="ep-nav-item-name"><?= e($item['name']) ?></div>
                            <div class="ep-nav-item-meta">
                                <?= $item['created'] ? date('d.m.Y', strtotime($item['created'])) : '—' ?>
                            </div>
                        </div>
                        <?php if ($active === $slug): ?>
                            <span class="ep-badge-on flex-shrink-0">Aktiv</span>
                        <?php endif; ?>
                    </div>
                </a>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>

    <!-- ── Content ── -->
    <div class="ep-content">
    <?php if ($current === null): ?>

        <div class="ep-empty">
            <i class="bi bi-file-earmark-richtext" style="font-size:3.5rem;"></i>
            <div class="fw-bold fs-5">Kein ePaper ausgewählt</div>
            <div style="font-size:.875rem;max-width:300px;">
                Wählen Sie eine Version aus der Liste oder legen Sie ein neues ePaper an.
            </div>
            <button class="btn btn-primary mt-2" data-bs-toggle="modal" data-bs-target="#createModal">
                <i class="bi bi-plus-lg me-1"></i>Erstes ePaper anlegen
            </button>
        </div>

    <?php else:
        $slug      = $currentId;
        $baseDir   = $ADMIN_DIR . '/' . $slug;
        $rootSub   = $current['root_subdir'] ?? '';
        $activeDir = $baseDir . ($rootSub !== '' ? '/' . $rootSub : '');
        $hasContent = epHasContent($baseDir);
        $hasRoot    = $hasContent && is_dir($activeDir) && epHasContent($activeDir);
        $dirInfo    = $hasContent ? epDirInfo($baseDir) : ['count' => 0, 'size' => 0];
        $isActive   = ($active === $slug);
        $allSubDirs = $hasContent ? epListDirs($baseDir) : [];
        $previewUrl = epPreviewUrl($slug, $rootSub);
    ?>

        <!-- Kopfzeile -->
        <div class="d-flex align-items-start justify-content-between mb-4 gap-3 flex-wrap">
            <div>
                <h5 class="mb-1 fw-bold"><?= e($current['name']) ?></h5>
                <?php if ($isActive): ?>
                    <span class="ep-badge-on"><i class="bi bi-check-circle-fill me-1"></i>Öffentlich aktiv</span>
                <?php else: ?>
                    <span class="ep-badge-off"><i class="bi bi-circle me-1"></i>Nicht aktiv</span>
                <?php endif; ?>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <?php if ($hasRoot): ?>
                <a href="<?= e($previewUrl) ?>" target="_blank" rel="noopener"
                   class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-eye me-1"></i>Vorschau
                </a>
                <?php endif; ?>
                <button class="btn btn-outline-danger btn-sm"
                        data-bs-toggle="modal" data-bs-target="#deleteModal">
                    <i class="bi bi-trash me-1"></i>Löschen
                </button>
            </div>
        </div>

        <div class="row g-4">

            <!-- Informationen -->
            <div class="col-12">
                <div class="card">
                    <div class="card-header py-2 px-3" style="font-size:.8rem;">
                        <i class="bi bi-info-circle me-1"></i>Informationen
                    </div>
                    <div class="card-body py-3 px-4">
                        <div class="ep-info-grid">
                            <span class="ep-info-lbl">Verzeichnis</span>
                            <span><code><?= e($slug) ?></code></span>
                            <span class="ep-info-lbl">Erstellt</span>
                            <span><?= $current['created'] ? date('d.m.Y H:i', strtotime($current['created'])) : '—' ?></span>
                            <?php if ($current['upload_date']): ?>
                            <span class="ep-info-lbl">Letzter Upload</span>
                            <span><?= date('d.m.Y H:i', strtotime($current['upload_date'])) ?></span>
                            <?php endif; ?>
                            <?php if (($current['source_type'] ?? '') === 'server' && !empty($current['source_zip'])): ?>
                            <span class="ep-info-lbl">Server-Quelle</span>
                            <span><code><?= e($current['source_zip']) ?></code></span>
                            <?php endif; ?>
                            <?php if ($hasContent): ?>
                            <span class="ep-info-lbl">Inhalt</span>
                            <span><?= number_format($dirInfo['count'], 0, ',', '.') ?> Dateien
                                  &nbsp;·&nbsp; <?= epFormatSize($dirInfo['size']) ?></span>
                            <?php endif; ?>
                            <?php if ($rootSub !== ''): ?>
                            <span class="ep-info-lbl">ePaper-Root</span>
                            <span><code><?= e($rootSub) ?></code></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Verzeichnis-Auswahl (nur nach Upload sichtbar) -->
            <?php if ($hasContent): ?>
            <div class="col-12">
                <div class="card">
                    <div class="card-header py-2 px-3 d-flex align-items-center gap-2" style="font-size:.8rem;">
                        <i class="bi bi-folder2-open me-1"></i>
                        ePaper-Verzeichnis wählen
                        <span class="ms-auto text-muted fw-normal" style="font-size:.75rem;">
                            Wählen Sie das Verzeichnis, das die <code>index.html</code> des ePapers enthält.
                        </span>
                    </div>
                    <div class="card-body p-0">
                        <form method="POST" action="epaper.php?action=set_root">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="slug"       value="<?= e($slug) ?>">
                            <div class="ep-dir-list">

                                <?php
                                // Wurzelverzeichnis
                                $rootHasIndex = file_exists($baseDir . '/index.html') || file_exists($baseDir . '/index.htm');
                                $isSelected   = ($rootSub === '');
                                ?>
                                <label class="ep-dir-item <?= $isSelected ? 'selected' : '' ?>">
                                    <input type="radio" name="subdir" value=""
                                           <?= $isSelected ? 'checked' : '' ?>>
                                    <i class="bi bi-folder-fill ep-dir-icon"></i>
                                    <span class="ep-dir-path">/ <span class="text-muted">(Wurzelverzeichnis)</span></span>
                                    <?php if ($rootHasIndex): ?>
                                        <span class="ep-dir-hint">index.html</span>
                                    <?php endif; ?>
                                </label>

                                <?php foreach ($allSubDirs as $sub):
                                    $subAbs      = $baseDir . '/' . $sub;
                                    $subHasIndex = file_exists($subAbs . '/index.html') || file_exists($subAbs . '/index.htm');
                                    $isSelected  = ($rootSub === $sub);
                                    $depth       = substr_count($sub, '/');
                                ?>
                                <label class="ep-dir-item <?= $isSelected ? 'selected' : '' ?>"
                                       style="padding-left: <?= 1.1 + $depth * 1.5 ?>rem;">
                                    <input type="radio" name="subdir" value="<?= e($sub) ?>"
                                           <?= $isSelected ? 'checked' : '' ?>>
                                    <i class="bi bi-folder-fill ep-dir-icon"></i>
                                    <span class="ep-dir-path"><?= e($sub) ?></span>
                                    <?php if ($subHasIndex): ?>
                                        <span class="ep-dir-hint">index.html</span>
                                    <?php endif; ?>
                                </label>
                                <?php endforeach; ?>

                            </div>
                            <div class="p-3 border-top">
                                <button type="submit" class="btn btn-primary btn-sm">
                                    <i class="bi bi-check2 me-1"></i>Auswahl speichern
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- ZIP hochladen -->
            <div class="col-lg-4">
                <div class="card h-100">
                    <div class="card-header py-2 px-3" style="font-size:.8rem;">
                        <i class="bi bi-cloud-upload me-1"></i>ZIP hochladen
                    </div>
                    <div class="card-body d-flex flex-column gap-3">
                        <div id="dropzone" class="ep-dropzone <?= $hasContent ? 'uploaded' : '' ?>">
                            <i class="bi bi-file-zip d-block mb-2" style="font-size:2rem;"></i>
                            <?php if ($hasContent): ?>
                                <div class="fw-semibold">Inhalt vorhanden</div>
                                <div style="font-size:.8rem;margin-top:.2rem;">Neues ZIP hochladen ersetzt den Inhalt</div>
                            <?php else: ?>
                                <div class="fw-semibold">ZIP hier ablegen</div>
                                <div style="font-size:.8rem;margin-top:.2rem;">oder klicken zum Auswählen</div>
                            <?php endif; ?>
                        </div>
                        <input type="file" id="zipInput" accept=".zip" class="d-none">
                        <div id="uploadMeta" class="ep-upload-meta">Noch keine Datei ausgewählt.</div>
                        <div id="uploadStatus" class="d-none">
                            <div class="progress mb-2" style="height:5px;">
                                <div id="uploadBar" class="progress-bar bg-danger" style="width:0%;transition:width .2s;"></div>
                            </div>
                            <div id="uploadMsg" class="text-muted text-center" style="font-size:.82rem;"></div>
                            <div id="uploadEta" class="text-muted text-center" style="font-size:.78rem;"></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- ZIP vom Server laden -->
            <div class="col-lg-4">
                <div class="card h-100">
                    <div class="card-header py-2 px-3" style="font-size:.8rem;">
                        <i class="bi bi-hdd me-1"></i>ZIP vom Server
                    </div>
                    <div class="card-body d-flex flex-column gap-3">
                        <p class="mb-0 text-muted" style="font-size:.82rem;line-height:1.5;">
                            Auswahl aus <code><?= e($ADMIN_DIR) ?></code>. Der vorhandene Inhalt dieses ePapers wird nach erfolgreicher Prüfung ersetzt.
                        </p>
                        <?php if ($serverZips): ?>
                        <form method="POST" action="epaper.php?action=server_zip" class="d-flex flex-column gap-3 h-100"
                              onsubmit="return confirm('Ausgewählte Server-ZIP importieren und den vorhandenen Inhalt ersetzen?')">
                            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                            <input type="hidden" name="slug" value="<?= e($slug) ?>">
                            <div>
                                <label for="serverZip" class="form-label fw-semibold">ZIP-Datei auswählen</label>
                                <select id="serverZip" name="server_zip" class="form-select" required>
                                    <option value="">Bitte auswählen …</option>
                                    <?php foreach ($serverZips as $zip): ?>
                                    <option value="<?= e($zip['name']) ?>"><?= e($zip['name']) ?> · <?= epFormatSize((int) $zip['size']) ?> · <?= date('d.m.Y H:i', (int) $zip['mtime']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-outline-primary mt-auto">
                                <i class="bi bi-folder2-open me-1"></i>Server-ZIP laden
                            </button>
                        </form>
                        <?php else: ?>
                        <div class="alert alert-secondary mb-0" style="font-size:.82rem;">
                            Keine lesbaren ZIP-Dateien im Server-Verzeichnis gefunden.
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Freigabe -->
            <div class="col-lg-4">
                <div class="card h-100">
                    <div class="card-header py-2 px-3" style="font-size:.8rem;">
                        <i class="bi bi-send-check me-1"></i>Freigabe
                    </div>
                    <div class="card-body d-flex flex-column gap-3">
                        <?php if ($isActive): ?>
                        <div class="alert alert-success py-2 px-3 mb-0" style="font-size:.875rem;">
                            <i class="bi bi-check-circle-fill me-1"></i>
                            Dieses ePaper ist <strong>öffentlich aktiv</strong>.
                        </div>
                        <?php else: ?>
                        <div class="alert alert-secondary py-2 px-3 mb-0" style="font-size:.875rem;">
                            <i class="bi bi-circle me-1"></i>
                            Dieses ePaper ist <strong>nicht aktiv</strong>.
                        </div>
                        <?php endif; ?>
                        <p class="mb-0" style="font-size:.85rem;color:#6b7280;line-height:1.55;">
                            Beim Freigeben wird der Inhalt dieses ePapers in den privaten
                            Veröffentlichungsspeicher kopiert und über den statischen Endpunkt
                            <a href="epaper_asset.php/published/" target="_blank" rel="noopener">öffentlich ausgeliefert</a>.
                        </p>
                        <div class="mt-auto">
                            <form method="POST" action="epaper.php?action=publish"
                                  onsubmit="return confirm('ePaper freigeben und öffentlich aktivieren?')">
                                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                                <input type="hidden" name="slug"       value="<?= e($slug) ?>">
                                <button type="submit" class="btn btn-danger w-100"
                                        <?= !$hasRoot ? 'disabled' : '' ?>>
                                    <i class="bi bi-send-check-fill me-1"></i>
                                    <?= $isActive ? 'Erneut freigeben' : 'Freigeben &amp; Aktivieren' ?>
                                </button>
                            </form>
                            <?php if (!$hasContent): ?>
                            <p class="text-muted text-center mb-0 mt-2" style="font-size:.78rem;">
                                Zuerst ein ZIP hochladen.
                            </p>
                            <?php elseif (!$hasRoot): ?>
                            <p class="text-muted text-center mb-0 mt-2" style="font-size:.78rem;">
                                Verzeichnis mit ePaper-Inhalt auswählen.
                            </p>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

        </div><!-- /row -->

    <?php endif; ?>
    </div><!-- /ep-content -->

</div><!-- /ep-wrap -->

<!-- ── Modal: Anlegen ── -->
<div class="modal fade" id="createModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered" style="max-width:430px;">
        <div class="modal-content">
            <form method="POST" action="epaper.php?action=store">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <div class="modal-header">
                    <h5 class="modal-title"><i class="bi bi-folder-plus me-2"></i>ePaper anlegen</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label fw-semibold">Bezeichnung</label>
                    <input type="text" name="name" class="form-control" required autofocus
                           placeholder="z. B. ePaper 01/2026">
                    <div class="form-text">Der Name wird automatisch als Verzeichnisname normalisiert.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Abbrechen</button>
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="bi bi-folder-plus me-1"></i>Anlegen
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($current !== null): ?>
<!-- ── Modal: Löschen ── -->
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered" style="max-width:420px;">
        <div class="modal-content">
            <form method="POST" action="epaper.php?action=delete">
                <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
                <input type="hidden" name="slug"       value="<?= e($currentId) ?>">
                <div class="modal-header bg-danger text-white">
                    <h5 class="modal-title"><i class="bi bi-trash me-2"></i>ePaper löschen</h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p class="mb-0">
                        Das ePaper <strong><?= e($current['name']) ?></strong> und alle enthaltenen
                        Dateien werden <strong>unwiderruflich</strong> gelöscht.
                    </p>
                    <?php if ($isActive): ?>
                    <div class="alert alert-warning py-2 px-3 mt-3 mb-0" style="font-size:.875rem;">
                        <i class="bi bi-exclamation-triangle me-1"></i>
                        Dieses ePaper ist aktuell öffentlich aktiv. Das öffentliche Verzeichnis
                        bleibt unberührt.
                    </div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Abbrechen</button>
                    <button type="submit" class="btn btn-danger btn-sm">
                        <i class="bi bi-trash me-1"></i>Endgültig löschen
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
(function () {
    const slug  = <?= json_encode($currentId) ?>;
    const csrf  = <?= json_encode($csrf) ?>;
    const dz    = document.getElementById('dropzone');
    const inp   = document.getElementById('zipInput');
    const meta  = document.getElementById('uploadMeta');
    const stat  = document.getElementById('uploadStatus');
    const bar   = document.getElementById('uploadBar');
    const msg   = document.getElementById('uploadMsg');
    const etaEl = document.getElementById('uploadEta');
    let statusPoll = null;

    function formatBytes(bytes) {
        if (!Number.isFinite(bytes) || bytes < 0) return '0 B';
        if (bytes < 1024) return Math.round(bytes) + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        if (bytes < 1024 * 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
        return (bytes / (1024 * 1024 * 1024)).toFixed(2) + ' GB';
    }

    function formatSeconds(sec) {
        if (!Number.isFinite(sec) || sec < 1) return '< 1 s';
        const s = Math.round(sec);
        const m = Math.floor(s / 60);
        const r = s % 60;
        if (m === 0) return s + ' s';
        if (m < 60) return m + ' min ' + String(r).padStart(2, '0') + ' s';
        const h = Math.floor(m / 60);
        const rm = m % 60;
        return h + ' h ' + String(rm).padStart(2, '0') + ' min';
    }

    function formatPercent(loaded, total) {
        if (!Number.isFinite(loaded) || !Number.isFinite(total) || total <= 0) return '0%';
        const raw = (loaded / total) * 100;
        if (raw <= 0) return '0%';
        if (raw < 1) return raw.toFixed(1) + '%';
        if (raw < 10) return raw.toFixed(1) + '%';
        return Math.round(raw) + '%';
    }

    function resetInput() {
        // Damit dieselbe Datei direkt erneut gewählt werden kann.
        inp.value = '';
    }

    function stopStatusPolling() {
        if (statusPoll) {
            clearInterval(statusPoll);
            statusPoll = null;
        }
    }

    function startStatusPolling(uploadId) {
        stopStatusPolling();
        statusPoll = setInterval(() => {
            fetch('epaper.php?action=upload_status&upload_id=' + encodeURIComponent(uploadId) + '&_=' + Date.now(), {
                cache: 'no-store'
            })
                .then(r => r.json())
                .then(data => {
                    if (!data || !data.ok || !data.status) return;
                    const st = data.status;
                    const p = Number(st.percent);
                    if (Number.isFinite(p)) {
                        const current = parseFloat(bar.style.width) || 0;
                        const next = Math.max(current, Math.max(0, Math.min(100, p)));
                        bar.style.width = next + '%';
                    }
                    if (typeof st.message === 'string' && st.message !== '') msg.textContent = st.message;
                    if (st.state === 'processing') {
                        const stepName = st.step ? String(st.step) : 'verarbeitung';
                        etaEl.textContent = 'Server-Schritt: ' + stepName;
                        bar.className = 'progress-bar progress-bar-striped progress-bar-animated bg-danger';
                    }
                    if (st.state === 'done') {
                        stopStatusPolling();
                        bar.className = 'progress-bar bg-success';
                        etaEl.textContent = 'Server-Verarbeitung abgeschlossen.';
                    }
                    if (st.state === 'error') {
                        stopStatusPolling();
                        bar.className = 'progress-bar bg-warning';
                        etaEl.textContent = 'Server-Verarbeitung fehlgeschlagen.';
                    }
                })
                .catch(() => {
                    // Polling ist optional; bei Fehlern den Uploadfluss nicht unterbrechen.
                });
        }, 700);
    }

    dz.addEventListener('click', () => {
        resetInput();
        inp.click();
    });
    dz.addEventListener('dragover',  e  => { e.preventDefault(); dz.classList.add('drag-over'); });
    dz.addEventListener('dragleave', ()  => dz.classList.remove('drag-over'));
    dz.addEventListener('drop',      e  => {
        e.preventDefault(); dz.classList.remove('drag-over');
        if (e.dataTransfer.files[0]) upload(e.dataTransfer.files[0]);
    });
    inp.addEventListener('change', () => { if (inp.files[0]) upload(inp.files[0]); });

    async function upload(file) {
        if (!file.name.toLowerCase().endsWith('.zip')) {
            alert('Bitte nur ZIP-Dateien hochladen.'); return;
        }
        meta.textContent = 'Ausgewählt: ' + file.name + ' (' + formatBytes(file.size) + ')';

        const uploadId = 'up_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10);
        const chunkSize = 600 * 1024;
        const chunkTotal = Math.max(1, Math.ceil(file.size / chunkSize));

        stat.classList.remove('d-none');
        bar.style.width = '0%';
        bar.className   = 'progress-bar bg-danger';
        msg.textContent = 'Wird hochgeladen …';
        etaEl.textContent = file.size > 0 ? '0 B / ' + formatBytes(file.size) : '';
        dz.style.pointerEvents = 'none';
        dz.style.opacity       = '.55';

        const startedAt = Date.now();
        let lastLoaded = 0;
        let lastTime = startedAt;
        let smoothSpeed = 0;

        function updateTransferUi(loadedBytes) {
            const loaded = Math.max(0, Math.min(file.size, loadedBytes));
            const rawPercent = file.size > 0 ? (loaded / file.size) * 100 : 0;
            bar.style.width = rawPercent + '%';

            const now = Date.now();
            const dt = Math.max(0.001, (now - lastTime) / 1000);
            const deltaBytes = Math.max(0, loaded - lastLoaded);
            const instant = deltaBytes / dt;
            smoothSpeed = smoothSpeed > 0 ? (smoothSpeed * 0.75 + instant * 0.25) : instant;

            const elapsed = Math.max(0.001, (now - startedAt) / 1000);
            const avgSpeed = loaded / elapsed;
            if (Number.isFinite(avgSpeed) && avgSpeed > 0) {
                const cap = avgSpeed * 3;
                smoothSpeed = Math.min(smoothSpeed, cap);
            }

            lastLoaded = loaded;
            lastTime = now;

            const speedLabel = smoothSpeed > 0 ? formatBytes(smoothSpeed) + '/s' : '…';
            const remaining = smoothSpeed > 0 ? (file.size - loaded) / smoothSpeed : NaN;

            msg.textContent = 'Upload läuft: ' + formatPercent(loaded, file.size);
            etaEl.textContent = formatBytes(loaded) + ' / ' + formatBytes(file.size)
                + ' • ' + speedLabel
                + ' • Restzeit: ' + formatSeconds(remaining);
        }

            function wait(ms) {
                return new Promise(resolve => setTimeout(resolve, ms));
            }

        function tryParseJsonLoose(text) {
            if (typeof text !== 'string') return null;
            const raw = text.trim();
            if (!raw) return null;
            try { return JSON.parse(raw); } catch {}

            // Manche Hosts hängen Warnings/HTML vor JSON an: letztes JSON-Objekt extrahieren.
            const first = raw.indexOf('{');
            const last = raw.lastIndexOf('}');
            if (first >= 0 && last > first) {
                const candidate = raw.slice(first, last + 1);
                try { return JSON.parse(candidate); } catch {}
            }
            return null;
        }

        function postWithTimeout(url, formData, timeoutMs) {
            return new Promise((resolve, reject) => {
                const xhr = new XMLHttpRequest();
                xhr.open('POST', url);
                xhr.timeout = timeoutMs;
                xhr.setRequestHeader('Accept', 'application/json');
                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');

                xhr.onload = () => {
                    const data = tryParseJsonLoose(xhr.responseText);

                    if (!data) {
                        if (xhr.status === 413) {
                            reject(new Error('Upload-Limit des Servers erreicht (HTTP 413).'));
                            return;
                        }
                        const snippet = String(xhr.responseText || '').replace(/\s+/g, ' ').trim().slice(0, 140);
                        reject(new Error('Ungültige Serverantwort (HTTP ' + xhr.status + (snippet ? ': ' + snippet : '') + ').'));
                        return;
                    }

                    if (xhr.status >= 200 && xhr.status < 300 && data && data.ok) {
                        resolve(data);
                        return;
                    }
                    const error = new Error((data && data.error) ? data.error : ('HTTP ' + xhr.status));
                    error.status = xhr.status;
                    const retryAfter = parseInt(xhr.getResponseHeader('Retry-After') || '', 10);
                    if (Number.isFinite(retryAfter) && retryAfter > 0) error.retryAfterMs = retryAfter * 1000;
                    reject(error);
                };

                xhr.onerror = () => reject(new Error('Netzwerkfehler beim Upload.'));
                xhr.ontimeout = () => reject(new Error('Upload-Timeout.'));
                xhr.send(formData);
            });
        }

        async function postChunkWithRetry(url, body, timeoutMs, maxAttempts = 6) {
            let attempt = 0;
            while (true) {
                attempt++;
                try {
                    return await new Promise((resolve, reject) => {
                        const xhr = new XMLHttpRequest();
                        xhr.open('POST', url);
                        xhr.timeout = timeoutMs;
                        xhr.setRequestHeader('Accept', 'application/json');
                        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                        xhr.setRequestHeader('Content-Type', 'application/octet-stream');

                        xhr.onload = () => {
                            const data = tryParseJsonLoose(xhr.responseText);
                            if (xhr.status >= 200 && xhr.status < 300 && data && data.ok) {
                                resolve(data);
                                return;
                            }

                            const snippet = String(xhr.responseText || '').replace(/\s+/g, ' ').trim().slice(0, 140);
                            const error = new Error((data && data.error)
                                ? data.error
                                : ('HTTP ' + xhr.status + (snippet ? ': ' + snippet : '')));
                            error.status = xhr.status;
                            const retryAfter = parseInt(xhr.getResponseHeader('Retry-After') || '', 10);
                            if (Number.isFinite(retryAfter) && retryAfter > 0) error.retryAfterMs = retryAfter * 1000;
                            reject(error);
                        };

                        xhr.onerror = () => {
                            const error = new Error('Netzwerkfehler beim Upload.');
                            error.status = 0;
                            reject(error);
                        };
                        xhr.ontimeout = () => {
                            const error = new Error('Upload-Timeout.');
                            error.status = 408;
                            reject(error);
                        };
                        xhr.send(body);
                    });
                } catch (err) {
                    const status = Number(err && err.status ? err.status : 0);
                    const retryable = status === 429 || status === 408 || status === 0 || status >= 500;
                    if (!retryable || attempt >= maxAttempts) throw err;

                    const retryAfterMs = Number(err && err.retryAfterMs ? err.retryAfterMs : 0);
                    const backoff = retryAfterMs > 0
                        ? retryAfterMs
                        : Math.min(15000, 900 * Math.pow(2, attempt - 1));

                    msg.textContent = 'Server limitiert Upload (HTTP ' + status + '), neuer Versuch ' + (attempt + 1) + '/' + maxAttempts + ' …';
                    etaEl.textContent = 'Kurze Wartezeit wegen Rate-Limit …';
                    await wait(backoff + Math.floor(Math.random() * 300));
                }
            }
        }

        try {
            for (let i = 0; i < chunkTotal; i++) {
                const start = i * chunkSize;
                const end = Math.min(file.size, start + chunkSize);
                const piece = file.slice(start, end);

                const q = 'epaper.php?action=upload_chunk'
                    + '&upload_id=' + encodeURIComponent(uploadId)
                    + '&slug=' + encodeURIComponent(slug)
                    + '&csrf_token=' + encodeURIComponent(csrf)
                    + '&chunk_index=' + encodeURIComponent(String(i))
                    + '&chunk_total=' + encodeURIComponent(String(chunkTotal));

                await postChunkWithRetry(q, piece, 60 * 1000);
                updateTransferUi(end);
                await wait(220);
            }

            bar.className = 'progress-bar progress-bar-striped progress-bar-animated bg-danger';
            msg.textContent = 'Dateiübertragung abgeschlossen, Server verarbeitet ZIP …';
            etaEl.textContent = 'Bitte kurz warten …';
            startStatusPolling(uploadId);

            const fdFinalize = new FormData();
            fdFinalize.append('upload_id', uploadId);
            fdFinalize.append('slug', slug);
            fdFinalize.append('csrf_token', csrf);
            fdFinalize.append('original_name', file.name);

            const res = await postWithTimeout('epaper.php?action=upload_finalize', fdFinalize, 30 * 60 * 1000);

            stopStatusPolling();
            bar.style.width = '100%';
            bar.className   = 'progress-bar bg-success';
            msg.textContent = '✓ ' + res.files + ' Dateien entpackt – Seite wird neu geladen …';
            etaEl.textContent = 'Upload und Verarbeitung abgeschlossen.';
            setTimeout(() => location.reload(), 1400);
        } catch (err) {
            stopStatusPolling();
            bar.className          = 'progress-bar bg-warning';
            msg.textContent        = 'Fehler: ' + (err && err.message ? err.message : 'Unbekannt');
            etaEl.textContent      = 'Bitte ZIP prüfen und erneut versuchen.';
            dz.style.pointerEvents = '';
            dz.style.opacity       = '';
            resetInput();
        }
    }
})();
</script>
<?php endif; ?>

<?php layoutEnd(); }
