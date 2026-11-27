<?php
/**
 * Newsletter-Logging: strukturierte Anzeige der Proxy-Dateien.
 */
require_once __DIR__ . '/config.php';
requireModule('newsletter');
require_once __DIR__ . '/layout.php';

const NL_LOG_MAX_ROWS = 5000;

$nlLogCsvPrimary = '/data/app/vhosts/adapter/newsletter_proxy/newsletter.csv';
$nlLogTxPrimary  = '/data/app/vhosts/adapter/newsletter_proxy/transactions.log';
define('NL_LOG_CSV_PATH', is_readable($nlLogCsvPrimary) ? $nlLogCsvPrimary : __DIR__ . '/newsletter.csv');
define('NL_LOG_TX_PATH', is_readable($nlLogTxPrimary) ? $nlLogTxPrimary : __DIR__ . '/transactions.log');

function nlLogFileMeta(string $path): array {
    clearstatcache(true, $path);
    return [
        'path'     => $path,
        'exists'   => file_exists($path),
        'readable' => is_readable($path),
        'size'     => is_readable($path) ? (int)filesize($path) : 0,
        'mtime'    => is_readable($path) ? (int)filemtime($path) : null,
    ];
}

function nlLogFmtBytes(int $bytes): string {
    if ($bytes < 1024) return $bytes . ' B';
    if ($bytes < 1048576) return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    return number_format($bytes / 1048576, 2, ',', '.') . ' MB';
}

function nlLogReadCsv(string $path, int $limit = NL_LOG_MAX_ROWS): array {
    if (!is_readable($path)) return ['columns' => [], 'rows' => [], 'truncated' => false, 'error' => null];

    $fh = fopen($path, 'rb');
    if (!$fh) return ['columns' => [], 'rows' => [], 'truncated' => false, 'error' => 'Datei konnte nicht geöffnet werden.'];

    $first = fgets($fh);
    if ($first === false) {
        fclose($fh);
        return ['columns' => [], 'rows' => [], 'truncated' => false, 'error' => null];
    }
    rewind($fh);

    $delimiter = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
    $headers = fgetcsv($fh, 0, $delimiter);
    if ($headers === false) {
        fclose($fh);
        return ['columns' => [], 'rows' => [], 'truncated' => false, 'error' => 'CSV-Header konnte nicht gelesen werden.'];
    }

    $headers = array_map(static fn($h) => trim((string)$h), $headers);
    $headers = array_map(static fn($h, $i) => $h !== '' ? $h : 'Spalte ' . ($i + 1), $headers, array_keys($headers));

    $rows = [];
    $line = 1;
    $truncated = false;
    while (($data = fgetcsv($fh, 0, $delimiter)) !== false) {
        $line++;
        if (count($rows) >= $limit) {
            $truncated = true;
            break;
        }
        $row = ['_line' => $line];
        foreach ($headers as $i => $header) {
            $row[$header] = $data[$i] ?? '';
        }
        $rows[] = $row;
    }
    fclose($fh);

    return ['columns' => array_merge(['_line'], $headers), 'rows' => $rows, 'truncated' => $truncated, 'error' => null];
}

function nlLogEmailDomain(string $email): string {
    $email = strtolower(trim($email));
    if (!str_contains($email, '@')) return '';
    return substr(strrchr($email, '@'), 1) ?: '';
}

function nlLogDateBucket(?string $value, string $format): string {
    if (!$value) return '';
    try {
        return (new DateTimeImmutable($value))->format($format);
    } catch (Throwable) {
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m)) {
            return $format === 'Y-m' ? substr($m[1], 0, 7) : $m[1];
        }
    }
    return '';
}

function nlLogReadTailLines(string $path, int $limit = NL_LOG_MAX_ROWS): array {
    if (!is_readable($path)) return ['lines' => [], 'truncated' => false, 'error' => null];
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if ($lines === false) return ['lines' => [], 'truncated' => false, 'error' => 'Logdatei konnte nicht gelesen werden.'];
    $truncated = count($lines) > $limit;
    if ($truncated) $lines = array_slice($lines, -$limit);
    return ['lines' => $lines, 'truncated' => $truncated, 'error' => null];
}

function nlLogParseTransaction(string $line, int $idx): array {
    $timestamp = '';
    $level = '';
    $message = trim($line);
    $email = '';
    $method = '';
    $status = '';

    $show = '';
    $salutation = '';
    $firstName = '';
    $lastName = '';
    $csvWritten = '';
    $forwarded = '';
    $dbSaved = '';
    $curlErrno = '';
    $curlError = '';
    $errors = '';
    $url = '';
    $isJson = false;

    $decoded = json_decode($line, true);
    if (is_array($decoded)) {
        $isJson = true;
        $timestamp = (string)($decoded['ts'] ?? '');
        $email = (string)($decoded['ernie'] ?? '');
        $url = (string)($decoded['url'] ?? '');
        $status = array_key_exists('http_code', $decoded) && $decoded['http_code'] !== null ? (string)$decoded['http_code'] : '';
        $curlErrno = array_key_exists('curl_errno', $decoded) && $decoded['curl_errno'] !== null ? (string)$decoded['curl_errno'] : '';
        $curlError = (string)($decoded['curl_error'] ?? '');
        $csvWritten = array_key_exists('csv_written', $decoded) ? ($decoded['csv_written'] ? 'ja' : 'nein') : '';
        $forwarded = array_key_exists('forwarded', $decoded) ? ($decoded['forwarded'] ? 'ja' : 'nein') : '';
        $dbSaved = array_key_exists('db_saved', $decoded) ? ($decoded['db_saved'] ? 'ja' : 'nein') : '';
        $errors = !empty($decoded['errors']) && is_array($decoded['errors']) ? implode('; ', array_map('strval', $decoded['errors'])) : '';

        $parts = parse_url($url);
        if (!empty($parts['query'])) {
            parse_str($parts['query'], $params);
            $email = $email !== '' ? $email : (string)($params['ernie'] ?? '');
            $show = (string)($params['show'] ?? '');
            $salutation = (string)($params['ernie_sal'] ?? '');
            $firstName = (string)($params['ernie_first'] ?? '');
            $lastName = (string)($params['ernie_last'] ?? '');
        }

        $level = $errors !== '' || $curlErrno !== '' && $curlErrno !== '0' || ($status !== '' && ((int)$status >= 400 || (int)$status === 0)) ? 'ERROR' : 'OK';
        $message = $errors !== ''
            ? $errors
            : trim(implode(' · ', array_filter([
                $status !== '' ? 'HTTP ' . $status : '',
                $curlErrno !== '' && $curlErrno !== '0' ? 'cURL ' . $curlErrno : '',
                $curlError,
            ])));
        if ($message === '') $message = 'OK';
    } elseif (preg_match('/^\[?(\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:[,.]\d+)?)(?:\]?[\s:,-]|$)/', $line, $m)) {
        $timestamp = str_replace('T', ' ', $m[1]);
    } elseif (preg_match('/^\[?(\d{2}\.\d{2}\.\d{4}\s+\d{2}:\d{2}:\d{2})\]?/', $line, $m)) {
        $timestamp = $m[1];
    }

    if (!$isJson && preg_match('/\b(DEBUG|INFO|NOTICE|WARN(?:ING)?|ERROR|CRITICAL|FATAL)\b/i', $line, $m)) {
        $level = strtoupper($m[1]);
        if ($level === 'WARNING') $level = 'WARN';
    }
    if (!$isJson && preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $line, $m)) {
        $email = $m[0];
    }
    if (!$isJson && preg_match('/\b(GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\b/', $line, $m)) {
        $method = $m[1];
    }
    if (!$isJson && (preg_match('/\b(?:status|code|HTTP\/\d(?:\.\d)?)[:= ]+([1-5]\d{2})\b/i', $line, $m) || preg_match('/"\s+([1-5]\d{2})\s+/', $line, $m))) {
        $status = $m[1];
    }

    return [
        '_line'     => $idx + 1,
        'timestamp' => $timestamp,
        'level'     => $level,
        'email'     => $email,
        'domain'    => nlLogEmailDomain($email),
        'salutation'=> $salutation,
        'firstname' => $firstName,
        'lastname'  => $lastName,
        'show'      => $show,
        'method'    => $method,
        'status'    => $status,
        'curl_errno'=> $curlErrno,
        'csv_written' => $csvWritten,
        'forwarded' => $forwarded,
        'db_saved'  => $dbSaved,
        'errors'    => $errors,
        'url'       => $url,
        'message'   => $message,
    ];
}

function nlLogCounterRows(array $counts, string $labelKey, string $labelName, string $countName = 'Anzahl'): array {
    arsort($counts);
    $rows = [];
    foreach ($counts as $key => $count) {
        $rows[] = [$labelKey => $key === '' ? 'leer' : (string)$key, $countName => $count];
    }
    return $rows;
}

function nlLogAggregateCsv(array $rows): array {
    $byMonth = [];
    $byDay = [];
    $domains = [];
    $salutations = [];
    $emails = [];
    foreach ($rows as $row) {
        $email = strtolower(trim((string)($row['email'] ?? '')));
        $received = (string)($row['received_at'] ?? '');
        $month = nlLogDateBucket($received, 'Y-m');
        $day = nlLogDateBucket($received, 'Y-m-d');
        if ($month !== '') $byMonth[$month] = ($byMonth[$month] ?? 0) + 1;
        if ($day !== '') $byDay[$day] = ($byDay[$day] ?? 0) + 1;
        $domain = nlLogEmailDomain($email);
        if ($domain !== '') $domains[$domain] = ($domains[$domain] ?? 0) + 1;
        $sal = trim((string)($row['salutation'] ?? ''));
        $salutations[$sal] = ($salutations[$sal] ?? 0) + 1;
        if ($email !== '') $emails[$email] = ($emails[$email] ?? 0) + 1;
    }

    ksort($byMonth);
    krsort($byDay);
    $duplicateEmails = array_filter($emails, static fn($count) => $count > 1);
    arsort($duplicateEmails);

    return [
        'byMonth' => array_map(static fn($month, $count) => ['Monat' => $month, 'Anmeldungen' => $count], array_keys($byMonth), $byMonth),
        'byDay' => array_slice(array_map(static fn($day, $count) => ['Tag' => $day, 'Anmeldungen' => $count], array_keys($byDay), $byDay), 0, 90),
        'domains' => array_slice(nlLogCounterRows($domains, 'Domain', 'Domain'), 0, 30),
        'salutations' => nlLogCounterRows($salutations, 'Anrede', 'Anrede'),
        'duplicates' => array_slice(array_map(static fn($email, $count) => ['E-Mail' => $email, 'Einträge' => $count], array_keys($duplicateEmails), $duplicateEmails), 0, 50),
        'uniqueEmails' => count($emails),
        'duplicateEmailCount' => count($duplicateEmails),
    ];
}

function nlLogAggregateTx(array $rows): array {
    $byDay = [];
    $codes = [];
    $shows = [];
    $domains = [];
    $errors = [];
    $success = 0;
    $failed = 0;
    $uniqueEmails = [];
    foreach ($rows as $row) {
        $day = nlLogDateBucket((string)($row['timestamp'] ?? ''), 'Y-m-d');
        $status = (string)($row['status'] ?? '');
        $ok = $status !== '' && (int)$status >= 200 && (int)$status < 400
            && (($row['curl_errno'] ?? '') === '' || (string)$row['curl_errno'] === '0')
            && trim((string)($row['errors'] ?? '')) === '';
        if ($ok) $success++; else $failed++;
        if ($day !== '') {
            $byDay[$day] ??= ['Tag' => $day, 'Gesamt' => 0, 'Erfolgreich' => 0, 'Fehler' => 0];
            $byDay[$day]['Gesamt']++;
            $byDay[$day][$ok ? 'Erfolgreich' : 'Fehler']++;
        }
        $codes[$status === '' ? 'kein HTTP-Code' : $status] = ($codes[$status === '' ? 'kein HTTP-Code' : $status] ?? 0) + 1;
        $shows[(string)($row['show'] ?? '')] = ($shows[(string)($row['show'] ?? '')] ?? 0) + 1;
        $domain = (string)($row['domain'] ?? '');
        if ($domain !== '') $domains[$domain] = ($domains[$domain] ?? 0) + 1;
        $email = strtolower(trim((string)($row['email'] ?? '')));
        if ($email !== '') $uniqueEmails[$email] = true;
        $err = trim((string)($row['errors'] ?? ''));
        if ($err === '' && (string)($row['curl_errno'] ?? '') !== '' && (string)$row['curl_errno'] !== '0') $err = 'cURL ' . $row['curl_errno'];
        if ($err === '' && $status !== '' && ((int)$status >= 400 || (int)$status === 0)) $err = 'HTTP ' . $status;
        if ($err !== '') $errors[$err] = ($errors[$err] ?? 0) + 1;
    }
    krsort($byDay);

    return [
        'byDay' => array_slice(array_values($byDay), 0, 90),
        'codes' => nlLogCounterRows($codes, 'HTTP-Code', 'HTTP-Code'),
        'shows' => nlLogCounterRows($shows, 'Projekt', 'Projekt'),
        'domains' => array_slice(nlLogCounterRows($domains, 'Domain', 'Domain'), 0, 30),
        'errors' => array_slice(nlLogCounterRows($errors, 'Fehler', 'Fehler'), 0, 30),
        'success' => $success,
        'failed' => $failed,
        'uniqueEmails' => count($uniqueEmails),
    ];
}

$csvMeta = nlLogFileMeta(NL_LOG_CSV_PATH);
$txMeta  = nlLogFileMeta(NL_LOG_TX_PATH);
$csvData = nlLogReadCsv(NL_LOG_CSV_PATH);
$txTail  = nlLogReadTailLines(NL_LOG_TX_PATH);
$txRows  = [];
foreach ($txTail['lines'] as $i => $line) {
    $txRows[] = nlLogParseTransaction($line, $i);
}

$csvColumns = $csvData['columns'];
$csvRows    = $csvData['rows'];
$txColumns  = ['_line', 'timestamp', 'level', 'email', 'domain', 'salutation', 'firstname', 'lastname', 'show', 'status', 'curl_errno', 'csv_written', 'forwarded', 'db_saved', 'errors', 'message'];
$csvAgg = nlLogAggregateCsv($csvRows);
$txAgg  = nlLogAggregateTx($txRows);
$txSuccessRate = count($txRows) > 0 ? round(($txAgg['success'] / count($txRows)) * 100, 1) : 0;

layoutStart('Newsletter Logging', 'newsletter_logging', 'newsletter');
?>
<style>
.nl-log-meta { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:1rem; margin-bottom:1rem; }
.nl-log-stat { border:1px solid #e9ecef; background:#fff; border-radius:8px; padding:1rem; }
.nl-log-stat .label { color:#6b7280; font-size:.75rem; font-weight:700; text-transform:uppercase; letter-spacing:.04em; }
.nl-log-stat .value { font-size:1.25rem; font-weight:700; color:#1f2937; margin-top:.2rem; }
.nl-log-stat .sub { color:#6b7280; font-size:.78rem; margin-top:.15rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.nl-log-table-card { min-height:520px; }
.nl-log-toolbar { display:flex; gap:.65rem; align-items:end; flex-wrap:wrap; padding:1rem; border-bottom:1px solid #e9ecef; background:#fff; }
.nl-log-toolbar .form-control,.nl-log-toolbar .form-select { min-width:150px; }
.nl-log-count { font-size:.8rem; color:#6b7280; margin-left:auto; padding-bottom:.45rem; }
.nl-log-table-wrap { max-height:62vh; overflow:auto; }
.nl-log-table th { position:sticky; top:0; z-index:2; background:#f8f9fb; cursor:pointer; user-select:none; white-space:nowrap; }
.nl-log-table th:hover { color:#C8001A; }
.nl-log-table td { vertical-align:top; font-size:.82rem; max-width:460px; }
.nl-log-table .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; }
.nl-log-message { white-space:pre-wrap; word-break:break-word; }
.nl-agg-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; padding:1rem; }
.nl-agg-box { border:1px solid #e9ecef; border-radius:8px; overflow:hidden; background:#fff; min-width:0; }
.nl-agg-title { padding:.75rem 1rem; background:#f8f9fb; border-bottom:1px solid #e9ecef; color:#C8001A; font-weight:700; font-size:.88rem; }
.nl-agg-box .nl-log-table-wrap { max-height:320px; }
.nl-level { display:inline-flex; align-items:center; justify-content:center; min-width:58px; border-radius:999px; padding:.15rem .5rem; font-size:.7rem; font-weight:700; background:#eef2f7; color:#475569; }
.nl-level.OK { background:rgba(22,163,74,.1); color:#15803d; }
.nl-level.ERROR,.nl-level.FATAL,.nl-level.CRITICAL { background:rgba(200,0,26,.1); color:#C8001A; }
.nl-level.WARN { background:rgba(245,158,11,.13); color:#92400e; }
.nl-level.INFO,.nl-level.NOTICE { background:rgba(37,99,235,.1); color:#1d4ed8; }
.nl-level.DEBUG { background:#f1f5f9; color:#64748b; }
.nl-status-ok { color:#15803d; font-weight:700; }
.nl-status-warn { color:#b45309; font-weight:700; }
.nl-status-error { color:#C8001A; font-weight:700; }
.nl-empty { padding:3rem 1rem; text-align:center; color:#6b7280; }
@media (max-width: 992px) { .nl-log-meta,.nl-agg-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } .nl-log-count { margin-left:0; width:100%; } }
@media (max-width: 576px) { .nl-log-meta { grid-template-columns:1fr; } }
@media (max-width: 768px) { .nl-agg-grid { grid-template-columns:1fr; } }
</style>

<div class="nl-log-meta">
    <div class="nl-log-stat">
        <div class="label">CSV-Einträge</div>
        <div class="value"><?= number_format(count($csvRows), 0, ',', '.') ?></div>
        <div class="sub"><?= number_format($csvAgg['uniqueEmails'], 0, ',', '.') ?> eindeutige E-Mails</div>
    </div>
    <div class="nl-log-stat">
        <div class="label">Doppelte E-Mails</div>
        <div class="value"><?= number_format($csvAgg['duplicateEmailCount'], 0, ',', '.') ?></div>
        <div class="sub">Mehrfach in newsletter.csv vorhanden</div>
    </div>
    <div class="nl-log-stat">
        <div class="label">Transactions erfolgreich</div>
        <div class="value"><?= number_format($txSuccessRate, 1, ',', '.') ?>%</div>
        <div class="sub"><?= number_format($txAgg['success'], 0, ',', '.') ?> OK · <?= number_format($txAgg['failed'], 0, ',', '.') ?> Fehler</div>
    </div>
    <div class="nl-log-stat">
        <div class="label">Dateistand</div>
        <div class="value"><?= $csvMeta['readable'] && $txMeta['readable'] ? 'Lesbar' : 'Prüfen' ?></div>
        <div class="sub">CSV <?= $csvMeta['readable'] ? nlLogFmtBytes($csvMeta['size']) : 'n/a' ?> · Log <?= $txMeta['readable'] ? nlLogFmtBytes($txMeta['size']) : 'n/a' ?></div>
    </div>
</div>

<?php if (!$csvMeta['readable'] || !$txMeta['readable']): ?>
<div class="alert alert-warning">
    <i class="bi bi-exclamation-triangle me-1"></i>
    Mindestens eine Datei ist nicht lesbar. Erwartet werden
    <code><?= e(NL_LOG_CSV_PATH) ?></code> und <code><?= e(NL_LOG_TX_PATH) ?></code>.
</div>
<?php endif; ?>

<div class="card nl-log-table-card">
    <div class="card-header py-3 d-flex align-items-center gap-2 flex-wrap">
        <span><i class="bi bi-journal-text me-2"></i>Newsletter Logging</span>
        <ul class="nav nav-pills ms-auto" id="nlLogTabs" role="tablist">
            <li class="nav-item" role="presentation">
                <button class="nav-link active" id="agg-tab" data-bs-toggle="pill" data-bs-target="#agg-pane" type="button" role="tab">Aggregationen</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="csv-tab" data-bs-toggle="pill" data-bs-target="#csv-pane" type="button" role="tab">newsletter.csv</button>
            </li>
            <li class="nav-item" role="presentation">
                <button class="nav-link" id="tx-tab" data-bs-toggle="pill" data-bs-target="#tx-pane" type="button" role="tab">transactions.log</button>
            </li>
        </ul>
    </div>
    <div class="tab-content">
        <div class="tab-pane fade show active" id="agg-pane" role="tabpanel" tabindex="0">
            <div class="nl-agg-grid">
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-calendar3 me-1"></i>Anmeldungen nach Monat</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggCsvMonthTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-calendar-day me-1"></i>Transactions nach Tag</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggTxDayTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-hdd-network me-1"></i>HTTP-Codes</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggTxCodeTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-window-sidebar me-1"></i>Projekt / show</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggTxShowTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-at me-1"></i>Top-Domains newsletter.csv</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggCsvDomainTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-exclamation-octagon me-1"></i>Fehlergruppen</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggTxErrorTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-person-vcard me-1"></i>Anreden newsletter.csv</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggCsvSalutationTable"></table></div>
                </div>
                <div class="nl-agg-box">
                    <div class="nl-agg-title"><i class="bi bi-files me-1"></i>Häufige Mehrfacheinträge</div>
                    <div class="nl-log-table-wrap"><table class="table table-sm table-hover mb-0 nl-log-table" id="aggCsvDuplicateTable"></table></div>
                </div>
            </div>
        </div>
        <div class="tab-pane fade" id="csv-pane" role="tabpanel" tabindex="0">
            <div class="nl-log-toolbar" data-table-toolbar="csv">
                <div>
                    <label class="form-label small fw-semibold mb-1">Suche</label>
                    <input type="search" class="form-control form-control-sm" data-filter-text placeholder="Alle Spalten filtern">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Spalte</label>
                    <select class="form-select form-select-sm" data-filter-column></select>
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Wert</label>
                    <input type="search" class="form-control form-control-sm" data-filter-value placeholder="Spaltenwert">
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-reset-filter><i class="bi bi-x-circle"></i> Zurücksetzen</button>
                <div class="nl-log-count" data-row-count></div>
            </div>
            <div class="nl-log-table-wrap">
                <table class="table table-sm table-hover mb-0 nl-log-table" id="csvTable"></table>
            </div>
        </div>
        <div class="tab-pane fade" id="tx-pane" role="tabpanel" tabindex="0">
            <div class="nl-log-toolbar" data-table-toolbar="tx">
                <div>
                    <label class="form-label small fw-semibold mb-1">Suche</label>
                    <input type="search" class="form-control form-control-sm" data-filter-text placeholder="Alle Spalten filtern">
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Level</label>
                    <select class="form-select form-select-sm" data-level-filter>
                        <option value="">Alle Level</option>
                    </select>
                </div>
                <div>
                    <label class="form-label small fw-semibold mb-1">Status</label>
                    <select class="form-select form-select-sm" data-status-filter>
                        <option value="">Alle Status</option>
                        <option value="2">2xx</option>
                        <option value="3">3xx</option>
                        <option value="4">4xx</option>
                        <option value="5">5xx</option>
                    </select>
                </div>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-reset-filter><i class="bi bi-x-circle"></i> Zurücksetzen</button>
                <div class="nl-log-count" data-row-count></div>
            </div>
            <div class="nl-log-table-wrap">
                <table class="table table-sm table-hover mb-0 nl-log-table" id="txTable"></table>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
  const datasets = {
    csv: {
      columns: <?= json_encode($csvColumns, JSON_UNESCAPED_UNICODE) ?>,
      rows: <?= json_encode($csvRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: <?= json_encode($csvColumns[0] ?? '_line') ?>,
      sortDir: 'desc'
    },
    tx: {
      columns: <?= json_encode($txColumns, JSON_UNESCAPED_UNICODE) ?>,
      rows: <?= json_encode($txRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'timestamp',
      sortDir: 'desc'
    },
    aggCsvMonth: {
      columns: ['Monat', 'Anmeldungen'],
      rows: <?= json_encode($csvAgg['byMonth'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Monat',
      sortDir: 'desc'
    },
    aggTxDay: {
      columns: ['Tag', 'Gesamt', 'Erfolgreich', 'Fehler'],
      rows: <?= json_encode($txAgg['byDay'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Tag',
      sortDir: 'desc'
    },
    aggTxCode: {
      columns: ['HTTP-Code', 'Anzahl'],
      rows: <?= json_encode($txAgg['codes'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Anzahl',
      sortDir: 'desc'
    },
    aggTxShow: {
      columns: ['Projekt', 'Anzahl'],
      rows: <?= json_encode($txAgg['shows'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Anzahl',
      sortDir: 'desc'
    },
    aggCsvDomain: {
      columns: ['Domain', 'Anzahl'],
      rows: <?= json_encode($csvAgg['domains'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Anzahl',
      sortDir: 'desc'
    },
    aggTxError: {
      columns: ['Fehler', 'Anzahl'],
      rows: <?= json_encode($txAgg['errors'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Anzahl',
      sortDir: 'desc'
    },
    aggCsvSalutation: {
      columns: ['Anrede', 'Anzahl'],
      rows: <?= json_encode($csvAgg['salutations'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Anzahl',
      sortDir: 'desc'
    },
    aggCsvDuplicate: {
      columns: ['E-Mail', 'Einträge'],
      rows: <?= json_encode($csvAgg['duplicates'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>,
      sortKey: 'Einträge',
      sortDir: 'desc'
    }
  };

  const labels = {
    _line: '#',
    timestamp: 'Zeit',
    level: 'Level',
    email: 'E-Mail',
    domain: 'Domain',
    salutation: 'Anrede',
    firstname: 'Vorname',
    lastname: 'Nachname',
    show: 'Projekt',
    method: 'Methode',
    status: 'Status',
    curl_errno: 'cURL',
    csv_written: 'CSV',
    forwarded: 'Weitergeleitet',
    db_saved: 'DB',
    errors: 'Fehler',
    message: 'Nachricht'
  };

  function initStaticTable(type, tableId) {
    const data = datasets[type];
    const table = document.getElementById(tableId);
    function render() {
      const rows = [...data.rows].sort((a, b) => compareValues(a[data.sortKey], b[data.sortKey], data.sortDir));
      drawTable(table, type, data.columns, rows, data.sortKey, data.sortDir, nextSort => {
        data.sortDir = data.sortKey === nextSort && data.sortDir === 'asc' ? 'desc' : 'asc';
        data.sortKey = nextSort;
        render();
      });
    }
    render();
  }

  function initTable(type, tableId) {
    const table = document.getElementById(tableId);
    const toolbar = document.querySelector(`[data-table-toolbar="${type}"]`);
    const data = datasets[type];
    const textInput = toolbar.querySelector('[data-filter-text]');
    const resetBtn = toolbar.querySelector('[data-reset-filter]');
    const countEl = toolbar.querySelector('[data-row-count]');
    const columnSelect = toolbar.querySelector('[data-filter-column]');
    const columnValue = toolbar.querySelector('[data-filter-value]');
    const levelSelect = toolbar.querySelector('[data-level-filter]');
    const statusSelect = toolbar.querySelector('[data-status-filter]');

    if (columnSelect) {
      columnSelect.innerHTML = '<option value="">Alle Spalten</option>' + data.columns
        .map(c => `<option value="${escAttr(c)}">${escHtml(labels[c] || c)}</option>`).join('');
    }
    if (levelSelect) {
      const levels = [...new Set(data.rows.map(r => r.level).filter(Boolean))].sort();
      levelSelect.innerHTML += levels.map(l => `<option value="${escAttr(l)}">${escHtml(l)}</option>`).join('');
    }

    function render() {
      const q = norm(textInput.value);
      const col = columnSelect?.value || '';
      const colQ = norm(columnValue?.value || '');
      const level = levelSelect?.value || '';
      const statusPrefix = statusSelect?.value || '';

      let rows = data.rows.filter(row => {
        if (q && !data.columns.some(c => norm(row[c]).includes(q))) return false;
        if (col && colQ && !norm(row[col]).includes(colQ)) return false;
        if (level && row.level !== level) return false;
        if (statusPrefix && !String(row.status || '').startsWith(statusPrefix)) return false;
        return true;
      });

      rows.sort((a, b) => compareValues(a[data.sortKey], b[data.sortKey], data.sortDir));
      drawTable(table, type, data.columns, rows, data.sortKey, data.sortDir, nextSort => {
        data.sortDir = data.sortKey === nextSort && data.sortDir === 'asc' ? 'desc' : 'asc';
        data.sortKey = nextSort;
        render();
      });
      countEl.textContent = rows.length.toLocaleString('de-DE') + ' von ' + data.rows.length.toLocaleString('de-DE') + ' Zeilen';
    }

    [textInput, columnSelect, columnValue, levelSelect, statusSelect].filter(Boolean)
      .forEach(el => el.addEventListener('input', render));
    resetBtn.addEventListener('click', () => {
      [textInput, columnValue].filter(Boolean).forEach(el => el.value = '');
      [columnSelect, levelSelect, statusSelect].filter(Boolean).forEach(el => el.value = '');
      render();
    });
    render();
  }

  function drawTable(table, type, columns, rows, sortKey, sortDir, onSort) {
    if (!columns.length) {
      table.innerHTML = '<tbody><tr><td><div class="nl-empty">Keine Daten vorhanden.</div></td></tr></tbody>';
      return;
    }
    const head = '<thead><tr>' + columns.map(c => {
      const mark = c === sortKey ? (sortDir === 'asc' ? ' ▲' : ' ▼') : '';
      return `<th data-sort="${escAttr(c)}">${escHtml(labels[c] || c)}${mark}</th>`;
    }).join('') + '</tr></thead>';

    const body = rows.length
      ? '<tbody>' + rows.map(row => '<tr>' + columns.map(c => renderCell(type, c, row[c])).join('') + '</tr>').join('') + '</tbody>'
      : '<tbody><tr><td colspan="' + columns.length + '"><div class="nl-empty">Keine Treffer.</div></td></tr></tbody>';

    table.innerHTML = head + body;
    table.querySelectorAll('th[data-sort]').forEach(th => {
      th.addEventListener('click', () => onSort(th.dataset.sort));
    });
  }

  function renderCell(type, column, value) {
    const text = value == null || value === '' ? '—' : String(value);
    if (type === 'tx' && column === 'level' && text !== '—') {
      return `<td><span class="nl-level ${escAttr(text)}">${escHtml(text)}</span></td>`;
    }
    if (type === 'tx' && column === 'status' && text !== '—') {
      const cls = text.startsWith('2') || text.startsWith('3') ? 'nl-status-ok' : (text.startsWith('4') ? 'nl-status-warn' : 'nl-status-error');
      return `<td class="${cls}">${escHtml(text)}</td>`;
    }
    if ((column === 'Fehler' || column === 'message' || column === 'errors') && text !== '—') {
      return `<td class="nl-log-message mono">${escHtml(text)}</td>`;
    }
    const cls = column === 'message' ? 'nl-log-message mono' : (column === '_line' || column === 'timestamp' || column === 'email' ? 'mono' : '');
    return `<td class="${cls}">${escHtml(text)}</td>`;
  }

  function compareValues(a, b, dir) {
    const av = a == null ? '' : String(a);
    const bv = b == null ? '' : String(b);
    const an = parseFloat(av.replace(',', '.'));
    const bn = parseFloat(bv.replace(',', '.'));
    let cmp;
    if (av !== '' && bv !== '' && !Number.isNaN(an) && !Number.isNaN(bn)) {
      cmp = an - bn;
    } else {
      cmp = av.localeCompare(bv, 'de', { numeric: true, sensitivity: 'base' });
    }
    return dir === 'asc' ? cmp : -cmp;
  }

  function norm(value) {
    return String(value == null ? '' : value).toLowerCase();
  }

  function escHtml(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  function escAttr(value) {
    return escHtml(value).replace(/`/g, '&#096;');
  }

  initStaticTable('aggCsvMonth', 'aggCsvMonthTable');
  initStaticTable('aggTxDay', 'aggTxDayTable');
  initStaticTable('aggTxCode', 'aggTxCodeTable');
  initStaticTable('aggTxShow', 'aggTxShowTable');
  initStaticTable('aggCsvDomain', 'aggCsvDomainTable');
  initStaticTable('aggTxError', 'aggTxErrorTable');
  initStaticTable('aggCsvSalutation', 'aggCsvSalutationTable');
  initStaticTable('aggCsvDuplicate', 'aggCsvDuplicateTable');
  initTable('csv', 'csvTable');
  initTable('tx', 'txTable');
})();
</script>
<?php layoutEnd(); ?>
