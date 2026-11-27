<?php
/**
 * BC2UserSync — Vorwärts-Migration aller BC-Member in die user-Tabelle.
 *
 * Datenfluss (maximal transparent, live nachvollziehbar):
 *   1) Business Central: alle Contacts mit gobMember = true (server-seitiger
 *      OData-Filter, nichts wird clientseitig ausgesiebt).
 *   2) Mapping BC-Contact → user-Spalten (bcMapContactToUser).
 *   3) Abgleich gegen die user-Tabelle (bcReconcileContactsToUsers):
 *        - bekannt (E-Mail, sonst id = BC-Nummer 'no') → nur geänderte Felder
 *        - unbekannt → als neues Mitglied anlegen
 *   4) Report: neu angelegt / aktualisiert / unverändert / Fehler + Dauer.
 *
 * Nach einem Execute-Lauf sind alle BC-Member in der user-Tabelle vorhanden.
 * Speicherschonend: seitenweiser Abruf (bcmlFetchAllPaged) + seitenweiser
 * Abgleich, KEINE Akkumulation der Datensätze.
 *
 * Endpunkte:
 *   bc2usersync.php                → Dashboard (Flow-Diagramm + Buttons + Live-Report)
 *   ?action=start (POST+CSRF)      → initialisiert einen client-getriebenen Chunk-Lauf (mode=preview|execute)
 *   ?action=step  (POST+CSRF)      → verarbeitet GENAU EINE Seite (Keyset no lt <last>, absteigend) und kehrt sofort zurück
 *   ?action=status                 → aktueller Stand (für Resume nach Reload)
 *   ?action=cron&token=<BC_CRON_TOKEN>[&dry=1] → unbeaufsichtigter Lauf am Stück (JSON)
 *
 * Warum Chunks: ein einzelner Request kann 108k Remote-DB-Writes nicht zuverlässig
 * durchhalten (Timeouts/Hänger). Der Client ruft `step` in Folge auf; jeder Step ist
 * kurz, der Cursor (last_no) wird nur bei Erfolg fortgeschrieben → transient robust.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/bc_member_lookup.php';
require_once __DIR__ . '/bc2usersync_history.php';

const B2U_FILTER = 'gobMember eq true';
const B2U_SELECT = 'no,eMail,firstName,surname,companyName,name,countryRegionCode,address,postCode,city,gobGender,gobMember';
const B2U_PAGE   = 500;
const B2U_DELTA_OVERLAP_DAYS = 2;

/** Pfad der Run-Sperre (verhindert parallele Migrationen). */
function b2uLockPath(): string { return __DIR__ . '/data/bc2usersync.lock'; }

/**
 * Exklusive, nicht blockierende Run-Sperre holen. Rückgabe:
 *   resource  = erhalten (offen halten bis Ende),
 *   false     = bereits ein Lauf aktiv,
 *   null      = Sperre nicht möglich (dann ohne Sperre fortfahren).
 */
function b2uAcquireLock()
{
    $dir = dirname(b2uLockPath());
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    $fh = @fopen(b2uLockPath(), 'c');
    if ($fh === false) return null;
    if (!@flock($fh, LOCK_EX | LOCK_NB)) { @fclose($fh); return false; }
    @ftruncate($fh, 0);
    @fwrite($fh, (string)getmypid() . ' ' . date('c') . "\n");
    @fflush($fh);
    return $fh;
}

function b2uReleaseLock($fh): void
{
    if (is_resource($fh)) { @flock($fh, LOCK_UN); @fclose($fh); }
}

/** Pfad der Status-/Fortschrittsdatei (die UI pollt diese). */
function b2uStatusPath(): string { return __DIR__ . '/data/bc2usersync_status.json'; }
function b2uCheckpointPath(): string { return __DIR__ . '/data/bc2usersync_checkpoint.json'; }

function b2uReadCheckpoint(): ?int
{
    $raw = @file_get_contents(b2uCheckpointPath());
    $data = is_string($raw) ? json_decode($raw, true) : null;
    $ts = is_array($data) ? (int)($data['last_success_ts'] ?? 0) : 0;
    return $ts > 0 ? $ts : null;
}

function b2uWriteCheckpoint(int $timestamp): bool
{
    $path = b2uCheckpointPath();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) return false;
    $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    $json = json_encode(['last_success_ts' => $timestamp, 'written_at' => date('c')], JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    @chmod($path, 0640);
    return true;
}

/** Previous successful start minus overlap, formatted for BC's date-only field. */
function b2uDeltaSince(): ?string
{
    $checkpoint = b2uReadCheckpoint();
    if ($checkpoint === null) return null;
    return date('Y-m-d', $checkpoint - B2U_DELTA_OVERLAP_DAYS * 86400);
}

function b2uFilter(string $lastNo = '', ?string $since = null): string
{
    $filter = B2U_FILTER;
    if ($since !== null) $filter .= ' and lastDateModified ge ' . $since;
    if ($lastNo !== '') $filter .= " and no lt '" . str_replace("'", "''", $lastNo) . "'";
    return $filter;
}

function b2uWriteStatus(array $s): void
{
    $dir = dirname(b2uStatusPath());
    if (!is_dir($dir)) @mkdir($dir, 0750, true);
    @file_put_contents(b2uStatusPath(), json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function b2uReadStatus(): array
{
    $f = b2uStatusPath();
    if (!is_readable($f)) return [];
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : [];
}

/**
 * Prüft, ob die für den Abgleich kritischen Indizes (user.email, user.id) existieren.
 * Ohne sie ist jeder Lookup ein Full-Scan → der Massen-Lauf wird zum Ende hin O(n²) langsam.
 * @return array{ok:bool,missing:string[]} — missing = fehlende Spalten-Indizes; ok=false bei Fehler
 */
function b2uIndexHealth(PDO $db): array
{
    try {
        $indexed = [];   // erste Spalte je Index reicht für einen "WHERE col = ?"-Lookup
        foreach ($db->query("SHOW INDEX FROM user") as $r) {
            if ((int)($r['Seq_in_index'] ?? 0) === 1) {
                $indexed[strtolower((string)($r['Column_name'] ?? ''))] = true;
            }
        }
    } catch (Throwable) {
        return ['ok' => false, 'missing' => []];
    }
    $missing = [];
    foreach (['email', 'id'] as $col) {
        if (empty($indexed[$col])) $missing[] = $col;
    }
    return ['ok' => true, 'missing' => $missing];
}

/**
 * Absicherung nach jedem Schreib-Lauf: kein Member darf ohne Passwort bleiben.
 * BC-Inserts setzen kein Passwort → hier wird für alle user mit password IS NULL
 * das Default-Passwort gesetzt. Gibt die Anzahl korrigierter Zeilen zurück.
 */
function b2uEnsurePasswords(PDO $db): int
{
    try {
        $st = $db->prepare("UPDATE user SET password = :pw WHERE password IS NULL OR password = ''");
        $st->execute([':pw' => defaultMemberCredential()]);
        return $st->rowCount();
    } catch (Throwable) {
        return 0;
    }
}

/** Verzeichnis der Sync-Protokolle. */
function b2uSyncLogDir(): string { return __DIR__ . '/sync-logs'; }

/**
 * Schreibt ein Markdown-Protokoll des Laufs nach sync-logs/ und gibt den Pfad zurück.
 * $totals: Zähler-Array (fetched/inserted/updated/unchanged/skipped_nonmember/errors/pw_fixed/...).
 * $meta:   optionale Zusatzangaben (mode, total_bc, duration, errorList[]).
 */
function b2uWriteSyncReport(array $totals, array $meta = []): string
{
    $dir = b2uSyncLogDir();
    if (!is_dir($dir)) @mkdir($dir, 0750, true);

    $ts   = date('Y-m-d H:i:s');
    $mode = (string)($meta['mode'] ?? 'execute');
    $file = $dir . '/sync_' . date('Y-m-d_His') . '_' . $mode . '.md';
    $num  = static fn($v) => number_format((int)$v, 0, ',', '.');

    $lines   = [];
    $lines[] = '# BC2UserSync — Protokoll';
    $lines[] = '';
    $lines[] = '| Feld | Wert |';
    $lines[] = '| --- | --- |';
    $lines[] = '| Zeitpunkt | ' . $ts . ' |';
    $lines[] = '| Modus | ' . (str_contains($mode, 'preview') ? 'Vorschau (Dry-Run)' : 'Migration (Execute)') . (str_starts_with($mode, 'delta_') ? ' — Delta' : '') . ' |';
    if (isset($meta['total_bc'])) $lines[] = '| BC-Member gesamt | ' . $num($meta['total_bc']) . ' |';
    if (isset($meta['duration'])) $lines[] = '| Dauer | ' . (int)$meta['duration'] . ' s |';
    $lines[] = '';
    $lines[] = '## Ergebnis';
    $lines[] = '';
    $lines[] = '| Aktion | Anzahl |';
    $lines[] = '| --- | ---: |';
    $lines[] = '| Verarbeitet | ' . $num($totals['fetched'] ?? 0) . ' |';
    $lines[] = '| Neu angelegt | ' . $num($totals['inserted'] ?? 0) . ' |';
    $lines[] = '| Aktualisiert | ' . $num($totals['updated'] ?? 0) . ' |';
    $lines[] = '| Unverändert | ' . $num($totals['unchanged'] ?? 0) . ' |';
    $lines[] = '| Kein Mitglied (übersprungen) | ' . $num($totals['skipped_nonmember'] ?? 0) . ' |';
    $lines[] = '| Fehler | ' . $num($totals['errors'] ?? 0) . ' |';
    $lines[] = '| Passwörter gesetzt (Default) | ' . $num($totals['pw_fixed'] ?? 0) . ' |';
    $lines[] = '';

    $errList = $meta['errorList'] ?? [];
    if ($errList) {
        $lines[] = '## Fehler';
        $lines[] = '';
        foreach (array_slice($errList, 0, 50) as $e) {
            $key = (string)($e['key'] ?? '?');
            $msg = (string)($e['error'] ?? '');
            $lines[] = '- `' . str_replace('`', '', $key) . '`: ' . str_replace(["\r", "\n"], ' ', $msg);
        }
        $lines[] = '';
    }

    @file_put_contents($file, implode("\n", $lines), LOCK_EX);
    return $file;
}

/**
 * Holt EINE Seite gobMember-Contacts per Keyset-Pagination (stabil, überschneidungsfrei):
 * sortiert nach `no` ABSTEIGEND, Cursor `no lt <lastNo>`. Leeres Ergebnis = Ende erreicht.
 * Absteigend, damit die neuesten Member (höchste `no`) zuerst abgeglichen werden.
 */
function b2uFetchPage(string $base, string $tok, array $timeouts, string $lastNo, ?string $since = null): array
{
    $flt = b2uFilter($lastNo, $since);
    $q = ['$filter' => $flt, '$orderby' => 'no desc', '$top' => B2U_PAGE, '$select' => B2U_SELECT];
    $j = bcmlHttpJson($base . '/contacts?' . http_build_query($q), $tok, $timeouts,
        ['Prefer: odata.maxpagesize=' . B2U_PAGE]);
    $out = [];
    foreach (($j['value'] ?? []) as $r) if (is_array($r)) $out[] = $r;
    return $out;
}

/**
 * Führt die Migration seitenweise aus und ruft $onPage(pageCounts, totals) je Seite.
 * @return array Gesamt-Zähler + Sample + Fehler.
 */
function b2uRun(PDO $db, bool $execute, callable $onPage, ?callable $onCount = null, ?string $since = null): array
{
    // Blockierte Schreibvorgänge dürfen den Lauf nicht einfrieren: Sperr-/Statement-
    // Timeout begrenzen → ein hängender Write wird zum gezählten Fehler, nicht zum Stillstand.
    try { $db->exec("SET SESSION innodb_lock_wait_timeout = 20"); } catch (Throwable) {}
    try { $db->exec("SET SESSION max_statement_time = 30"); }        catch (Throwable) {}   // MariaDB (Sekunden)

    $cfg  = bcmlConfig(['timeout' => (int)env('BC_LIST_TIMEOUT', '25')]);
    $tok  = bcmlToken($cfg);
    $base = rtrim($cfg['read_base'], '/');

    // Gesamtzahl vorab (nur für die Fortschrittsanzeige; scheitert nie hart).
    $totalBc  = 0;
    $startedTs = time();
    if ($onCount !== null) {
        try {
            $jc = bcmlHttpJson($base . '/contacts?' . http_build_query(
                ['$top' => 1, '$count' => 'true', '$filter' => b2uFilter('', $since)]), $tok, $cfg['timeouts']);
            $totalBc = (int)($jc['@odata.count'] ?? 0);
            $onCount($totalBc);
        } catch (Throwable) { $onCount(0); }
    }

    $T = ['fetched' => 0, 'inserted' => 0, 'updated' => 0, 'unchanged' => 0,
          'skipped' => 0, 'skipped_nonmember' => 0, 'errors' => 0];
    $sample = [];
    $errs   = [];

    // Schneller UID-Allocator: bcNextFreeUid() (kleinste Lücke) ist pro Insert VIEL zu
    // teuer (Full-Scan der user-Tabelle) und bringt den Voll-Import zum Stillstand.
    // Für den Massen-Import einmalig MAX(uid) lesen und je Insert hochzählen.
    try { $nextUid = (int)$db->query("SELECT COALESCE(MAX(uid),0) FROM user")->fetchColumn(); }
    catch (Throwable) { $nextUid = 0; }
    $uidAlloc = static function () use (&$nextUid) { return ++$nextUid; };

    $historyMode = $execute ? 'execute' : 'preview';
    $runId = b2uHistStartRun($db, $historyMode, 'cron', $totalBc, 'cron');

    $processPage = function (array $rows) use (&$T, &$sample, &$errs, $db, $execute, $onPage, $uidAlloc, $runId, $startedTs) {
            $base = $T;   // Snapshot vor dieser Seite (für den Zwischen-Fortschritt)
            $r = bcReconcileContactsToUsers($db, $rows, $execute, [
                'uid_allocator' => $uidAlloc,
                'progress_step' => 100,
                // Heartbeat je 100 Datensätze: laufende Gesamtsumme melden (Byte-Fluss).
                'on_progress'   => static function (int $i, array $cur) use ($onPage, $base) {
                    $onPage([
                        'fetched'           => $base['fetched'] + $i,
                        'inserted'          => $base['inserted'] + (int)$cur['inserted'],
                        'updated'           => $base['updated'] + (int)$cur['updated'],
                        'unchanged'         => $base['unchanged'] + (int)$cur['unchanged'],
                        'skipped'           => $base['skipped'] + (int)$cur['skipped'],
                        'skipped_nonmember' => $base['skipped_nonmember'] + (int)$cur['skipped_nonmember'],
                        'errors'            => $base['errors'] + count($cur['errors']),
                    ]);
                },
            ]);
            foreach (['inserted', 'updated', 'unchanged', 'skipped', 'skipped_nonmember'] as $k) {
                $T[$k] += (int)($r[$k] ?? 0);
            }
            $T['errors']  += count($r['errors'] ?? []);
            $T['fetched'] += count($rows);
            foreach (($r['details'] ?? []) as $d) {
                if (($d['action'] === 'insert' || $d['action'] === 'update') && count($sample) < 200) $sample[] = $d;
            }
            foreach (($r['errors'] ?? []) as $e) { if (count($errs) < 50) $errs[] = $e; }
            b2uHistRecordPage($db, $runId, $r['details'] ?? [], $r['errors'] ?? []);
            b2uHistUpdateRun($db, $runId, $T + ['duration' => time() - $startedTs]);
            $onPage($T);
        };

    if ($since !== null) {
        $lastNo = '';
        do {
            $rows = b2uFetchPage($base, $tok, $cfg['timeouts'], $lastNo, $since);
            if (!$rows) break;
            $processPage($rows);
            $lastNo = (string)($rows[count($rows) - 1]['no'] ?? '');
            if ($lastNo === '') throw new RuntimeException('Delta-Seite ohne BC-Nummer; Lauf abgebrochen.');
        } while (count($rows) === B2U_PAGE);
    } else {
        bcmlFetchAllPaged($base . '/contacts', B2U_FILTER, $tok, $cfg['timeouts'],
            ['max_records' => 500000, 'page_size' => B2U_PAGE, 'select' => B2U_SELECT], $processPage);
    }

    // Absicherung: nach dem Schreib-Lauf darf kein Member ohne Passwort bleiben.
    if ($execute) $T['pw_fixed'] = b2uEnsurePasswords($db);

    $checkpointSaved = false;
    if ($execute && $T['errors'] === 0) {
        $checkpointSaved = b2uWriteCheckpoint($startedTs);
        if (!$checkpointSaved) {
            $T['errors']++;
            $errs[] = ['key' => 'checkpoint', 'error' => 'Checkpoint konnte nicht gespeichert werden; nächster Delta-Lauf muss den vorherigen Zeitraum erneut abdecken.'];
        }
    }

    // Protokoll je Lauf nach sync-logs/ ablegen.
    $report = b2uWriteSyncReport($T, [
        'mode'      => $since !== null ? ($execute ? 'delta_execute' : 'delta_preview') : ($execute ? 'execute' : 'preview'),
        'total_bc'  => $totalBc,
        'duration'  => time() - $startedTs,
        'errorList' => $errs,
    ]);
    b2uHistUpdateRun($db, $runId, $T + ['duration' => time() - $startedTs, 'report' => basename($report)], $T['errors'] > 0 ? 'error' : 'done');

    return ['totals' => $T, 'sample' => $sample, 'errors' => $errs, 'report' => $report,
        'run_id' => $runId, 'delta' => $since !== null, 'since' => $since, 'checkpoint_saved' => $checkpointSaved];
}

// ── Cron-Endpunkt (ohne Login, Token-geschützt) ──────────────────────────────
if (($_GET['action'] ?? '') === 'cron') {
    header('Content-Type: application/json; charset=utf-8');
    $want = (string)env('BC_CRON_TOKEN');
    $got  = trim((string)($_GET['token'] ?? ''));
    if ($want === '' || $got === '' || !hash_equals($want, $got)) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'unauthorized']);
        exit;
    }
    @set_time_limit(0);
    @ini_set('memory_limit', '512M');
    $dry     = (($_GET['dry'] ?? '') === '1');
    $deltaRequested = (($_GET['delta'] ?? '') === '1');
    $since = $deltaRequested ? b2uDeltaSince() : null;
    $started = microtime(true);
    $total   = 0;
    // Nur ein schreibender Lauf gleichzeitig.
    $lock = $dry ? null : b2uAcquireLock();
    if ($lock === false) {
        echo json_encode(['ok' => false, 'error' => 'Es läuft bereits eine Migration.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    try {
        $out = b2uRun(getDb(), !$dry, static function () {}, static function (int $n) use (&$total) { $total = $n; }, $since);
        echo json_encode([
            'ok'       => true,
            'dry'      => $dry,
            'delta_requested' => $deltaRequested,
            'delta_used' => $out['delta'],
            'since' => $out['since'],
            'checkpoint_saved' => $out['checkpoint_saved'],
            'total_bc' => $total,
            'duration' => round(microtime(true) - $started, 1),
        ] + $out['totals'], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } finally {
        b2uReleaseLock($lock);
    }
    exit;
}

requireModule('bc');

// ── Status-Poll: aktueller Fortschritt aus der Statusdatei (für Resume) ──────
if (($_GET['action'] ?? '') === 'status') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-cache');
    $s = b2uReadStatus();
    if (!$s) $s = ['phase' => 'idle', 'running' => false];
    echo json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"phase":"idle"}';
    exit;
}

// ── Start: initialisiert einen client-getriebenen Chunk-Lauf ─────────────────
// Der Client ruft danach WIEDERHOLT ?action=step auf. Jeder Step verarbeitet
// nur EINE Seite (kurzer Request) → kein Proxy-/Server-Timeout, wiederaufnehmbar.
if (($_GET['action'] ?? '') === 'start') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token — bitte Seite neu laden.']); exit; }
    @set_time_limit(60);
    $requestedMode = (string)($_POST['mode'] ?? 'preview');
    $execute = in_array($requestedMode, ['execute', 'delta_execute'], true);
    $deltaRequested = in_array($requestedMode, ['delta_preview', 'delta_execute'], true);
    $since = $deltaRequested ? b2uDeltaSince() : null;

    // Weicher Schutz gegen parallele Execute-Läufe (Statusdatei frisch & laufend).
    $prev = b2uReadStatus();
    if ($execute && !empty($prev['running']) && ($prev['mode'] ?? '') === 'execute'
        && !empty($prev['updated_at']) && (time() - strtotime((string)$prev['updated_at'])) < 60) {
        echo json_encode(['ok' => false, 'error' => 'Es läuft bereits eine Migration.']);
        exit;
    }

    $total = 0;
    try {
        $cfg = bcmlConfig(['timeout' => (int)env('BC_LIST_TIMEOUT', '25')]);
        $tok = bcmlToken($cfg);
        $base = rtrim($cfg['read_base'], '/');
        $jc = bcmlHttpJson($base . '/contacts?' . http_build_query(
            ['$top' => 1, '$count' => 'true', '$filter' => b2uFilter('', $since)]), $tok, $cfg['timeouts']);
        $total = (int)($jc['@odata.count'] ?? 0);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => 'BC nicht erreichbar: ' . $e->getMessage()]);
        exit;
    }

    $st = ['phase' => 'running', 'running' => true, 'mode' => $execute ? 'execute' : 'preview',
        'delta_requested' => $deltaRequested, 'delta' => $since !== null, 'since' => $since,
        'total' => $total, 'last_no' => '', 'fetched' => 0, 'inserted' => 0, 'updated' => 0,
        'unchanged' => 0, 'skipped_nonmember' => 0, 'errors' => 0, 'duration' => 0,
        'started_ts' => time(), 'started_at' => date('c'), 'updated_at' => date('c'),
        'sample' => [], 'errorList' => []];
    $db = getDb();
    if (!empty($prev['run_id']) && !empty($prev['running'])) {
        b2uHistUpdateRun($db, (int)$prev['run_id'], $prev, 'aborted');
    }
    $st['run_id'] = b2uHistStartRun($db, $st['mode'], 'web', $total, (string)($_SESSION['admin_user'] ?? ''));
    b2uWriteStatus($st);
    echo json_encode(['ok' => true] + $st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ── Step: verarbeitet GENAU EINE Seite und kehrt sofort zurück ───────────────
// Cursor = last_no (Keyset-Pagination: no lt <last_no>, absteigend → neueste zuerst).
// Bei Fehler wird last_no NICHT fortgeschrieben → der Client wiederholt denselben Step (idempotent).
if (($_GET['action'] ?? '') === 'step') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['ok' => false, 'error' => 'Ungültiges CSRF-Token — bitte Seite neu laden.']); exit; }
    @set_time_limit(120);
    @ini_set('memory_limit', '512M');

    $st = b2uReadStatus();
    if (!$st || empty($st['phase'])) { echo json_encode(['ok' => false, 'error' => 'Kein aktiver Lauf — bitte neu starten.']); exit; }
    if (($st['phase'] ?? '') === 'done') { echo json_encode(['ok' => true] + $st); exit; }

    $execute = (($st['mode'] ?? '') === 'execute');
    $startedTs = (int)($st['started_ts'] ?? time());

    try {
        $cfg = bcmlConfig(['timeout' => (int)env('BC_LIST_TIMEOUT', '25')]);
        $tok = bcmlToken($cfg);
        $base = rtrim($cfg['read_base'], '/');
        $rows = b2uFetchPage($base, $tok, $cfg['timeouts'], (string)($st['last_no'] ?? ''), !empty($st['delta']) ? (string)$st['since'] : null);

        if (!$rows) {   // keine weiteren Datensätze → fertig
            // Absicherung: kein Member darf ohne Passwort bleiben (BC-Inserts setzen keins).
            if ($execute) { try { $st['pw_fixed'] = b2uEnsurePasswords(getDb()); } catch (Throwable) {} }
            $st['checkpoint_saved'] = false;
            if ($execute && (int)($st['errors'] ?? 0) === 0) {
                $st['checkpoint_saved'] = b2uWriteCheckpoint($startedTs);
                if (!$st['checkpoint_saved']) {
                    $st['errors'] = (int)($st['errors'] ?? 0) + 1;
                    $st['errorList'][] = ['key' => 'checkpoint', 'error' => 'Checkpoint konnte nicht gespeichert werden; der nächste Delta-Lauf wiederholt den Zeitraum.'];
                }
            }
            $st['phase'] = 'done'; $st['running'] = false;
            $st['duration'] = time() - $startedTs; $st['updated_at'] = date('c');
            // Protokoll je Lauf nach sync-logs/ ablegen.
            try {
                $st['report'] = basename(b2uWriteSyncReport($st, [
                    'mode'      => !empty($st['delta']) ? ($execute ? 'delta_execute' : 'delta_preview') : ($execute ? 'execute' : 'preview'),
                    'total_bc'  => (int)($st['total'] ?? 0),
                    'duration'  => (int)($st['duration'] ?? 0),
                    'errorList' => $st['errorList'] ?? [],
                ]));
            } catch (Throwable) {}
            b2uHistUpdateRun(getDb(), isset($st['run_id']) ? (int)$st['run_id'] : null, $st, (int)($st['errors'] ?? 0) > 0 ? 'error' : 'done');
            b2uWriteStatus($st);
            echo json_encode(['ok' => true] + $st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $db = getDb();
        try { $db->exec("SET SESSION innodb_lock_wait_timeout = 15"); } catch (Throwable) {}
        try { $db->exec("SET SESSION max_statement_time = 30"); }        catch (Throwable) {}
        $nextUid = (int)$db->query("SELECT COALESCE(MAX(uid),0) FROM user")->fetchColumn();
        $alloc = static function () use (&$nextUid) { return ++$nextUid; };

        $r = bcReconcileContactsToUsers($db, $rows, $execute, ['uid_allocator' => $alloc]);

        // Cursor + Zähler NUR bei Erfolg fortschreiben.
        $st['last_no']  = (string)($rows[count($rows) - 1]['no'] ?? ($st['last_no'] ?? ''));
        $st['fetched']  = (int)$st['fetched'] + count($rows);
        foreach (['inserted', 'updated', 'unchanged', 'skipped_nonmember'] as $k) {
            $st[$k] = (int)($st[$k] ?? 0) + (int)($r[$k] ?? 0);
        }
        $st['errors'] = (int)($st['errors'] ?? 0) + count($r['errors'] ?? []);

        $sample = $st['sample'] ?? [];
        foreach (($r['details'] ?? []) as $d) {
            if (($d['action'] === 'insert' || $d['action'] === 'update') && count($sample) < 200) $sample[] = $d;
        }
        $st['sample'] = $sample;
        $el = $st['errorList'] ?? [];
        foreach (($r['errors'] ?? []) as $e) { if (count($el) < 50) $el[] = $e; }
        $st['errorList'] = $el;

        $st['duration']   = time() - $startedTs;
        $runId = isset($st['run_id']) ? (int)$st['run_id'] : null;
        b2uHistRecordPage($db, $runId, $r['details'] ?? [], $r['errors'] ?? []);
        b2uHistUpdateRun($db, $runId, $st);
        $st['updated_at'] = date('c');
        b2uWriteStatus($st);
        echo json_encode(['ok' => true] + $st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        // Cursor NICHT fortschreiben → Client wiederholt den Step.
        echo json_encode(['ok' => false, 'retry' => true, 'error' => $e->getMessage()] + $st, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

require_once __DIR__ . '/layout.php';
layoutStart('BC2UserSync', 'bc');
?>
<style>
.b2u-flow { display:flex; align-items:stretch; gap:0; flex-wrap:wrap; margin:1.25rem 0 1.75rem; }
.b2u-stage {
    flex:1 1 0; min-width:180px; background:#fff; border:1.5px solid #e5e7eb; border-radius:12px;
    padding:1.1rem 1.15rem; position:relative; transition:border-color .25s, box-shadow .25s, background .25s;
}
.b2u-stage.active { border-color:#c8102e; box-shadow:0 4px 16px rgba(200,16,46,.12); }
.b2u-stage.done   { border-color:#16a34a; background:#f7fdf9; }
.b2u-stage-icon {
    width:40px; height:40px; border-radius:10px; display:flex; align-items:center; justify-content:center;
    font-size:1.2rem; margin-bottom:.6rem; background:#f1f5f9; color:#64748b; transition:all .25s;
}
.b2u-stage.active .b2u-stage-icon { background:rgba(200,16,46,.1);  color:#c8102e; }
.b2u-stage.done   .b2u-stage-icon { background:rgba(22,163,74,.12); color:#16a34a; }
.b2u-stage-num { position:absolute; top:.7rem; right:.85rem; font-size:.72rem; font-weight:700; color:#cbd5e1; }
.b2u-stage-title { font-size:.92rem; font-weight:700; color:#1a1d23; margin-bottom:.15rem; }
.b2u-stage-sub   { font-size:.78rem; color:#6b7280; line-height:1.45; }
.b2u-stage-metric { margin-top:.55rem; font-size:1.35rem; font-weight:700; color:#1a1d23; font-family:Georgia,serif; }
.b2u-stage-metric small { font-size:.72rem; font-weight:600; color:#94a3b8; font-family:inherit; }
.b2u-arrow { display:flex; align-items:center; justify-content:center; color:#cbd5e1; font-size:1.4rem; padding:0 .35rem; }
@media (max-width: 900px){ .b2u-arrow{ transform:rotate(90deg); width:100%; padding:.15rem 0; } .b2u-stage{ flex-basis:100%; } }

.b2u-kpis { display:grid; grid-template-columns:repeat(auto-fit,minmax(120px,1fr)); gap:.75rem; margin-bottom:1rem; }
.b2u-kpi { background:#fff; border:1px solid #e5e7eb; border-radius:10px; padding:.85rem 1rem; text-align:center; }
.b2u-kpi .v { font-size:1.5rem; font-weight:700; font-family:Georgia,serif; line-height:1; }
.b2u-kpi .l { font-size:.72rem; font-weight:600; text-transform:uppercase; letter-spacing:.05em; color:#94a3b8; margin-top:.35rem; }
.b2u-kpi.ins .v{ color:#16a34a; } .b2u-kpi.upd .v{ color:#1d4ed8; } .b2u-kpi.unc .v{ color:#64748b; } .b2u-kpi.err .v{ color:#dc2626; }

.b2u-feed { max-height:280px; overflow:auto; border:1px solid #e5e7eb; border-radius:10px; background:#fff; }
.b2u-feed table { margin:0; font-size:.8rem; }
.b2u-feed thead th { position:sticky; top:0; background:#f8fafc; z-index:1; font-size:.7rem; text-transform:uppercase; letter-spacing:.04em; color:#94a3b8; }
</style>

<div class="d-flex align-items-start justify-content-between mb-2 flex-wrap gap-2">
    <div>
        <h5 class="fw-bold mb-1"><i class="bi bi-arrow-left-right text-danger me-2"></i>BC2UserSync</h5>
        <p class="text-muted mb-0 small">Alle Business-Central-Member (<code>gobMember = true</code>) transparent in die user-Tabelle migrieren.</p>
    </div>
    <div class="d-flex gap-2">
        <button id="b2uPreview" class="btn btn-outline-secondary btn-sm"><i class="bi bi-search me-1"></i>Vorschau (Dry-Run)</button>
        <button id="b2uExecute" class="btn btn-danger btn-sm"><i class="bi bi-database-check me-1"></i>Migration starten</button>
        <button id="b2uDeltaPreview" class="btn btn-outline-primary btn-sm"><i class="bi bi-lightning me-1"></i>Delta-Vorschau</button>
        <button id="b2uDeltaExecute" class="btn btn-primary btn-sm"><i class="bi bi-lightning-charge me-1"></i>Delta ausführen</button>
    </div>
</div>
<div class="text-muted small mb-3">Delta nutzt <code>lastDateModified</code> mit zwei Tagen Überlappung. Ohne erfolgreichen Vollabgleich-Checkpoint wird automatisch der Vollbestand verarbeitet.</div>

<?php
$b2uIdx = b2uIndexHealth(getDb());
if ($b2uIdx['ok'] && $b2uIdx['missing']):
    $missCols = implode(', ', array_map(static fn($c) => "user.$c", $b2uIdx['missing']));
    $ddl = implode("\n", array_map(static fn($c) => "CREATE INDEX idx_user_{$c} ON user ({$c});", $b2uIdx['missing']));
?>
<div class="alert alert-warning d-flex align-items-start gap-2 py-2 px-3 mb-3" style="font-size:.85rem;">
    <i class="bi bi-exclamation-triangle-fill mt-1"></i>
    <div>
        <strong>Fehlender Index:</strong> Auf <code><?= e($missCols) ?></code> liegt kein Index.
        Der Abgleich macht dann pro Member einen Full-Scan und wird bei großen Läufen zum Ende hin
        deutlich langsamer. Einmalig ausführen:
        <pre class="mb-0 mt-2 p-2 rounded" style="background:#0d1117;color:#e6edf3;font-size:.78rem;overflow-x:auto;"><?= e($ddl) ?></pre>
    </div>
</div>
<?php endif; ?>

<!-- Flow-Diagramm -->
<div class="b2u-flow">
    <div class="b2u-stage" id="stage-1">
        <div class="b2u-stage-num">01</div>
        <div class="b2u-stage-icon"><i class="bi bi-cloud-arrow-down"></i></div>
        <div class="b2u-stage-title">Business Central</div>
        <div class="b2u-stage-sub">Contacts mit <code>gobMember = true</code></div>
        <div class="b2u-stage-metric" id="m-total">–<small> Member</small></div>
    </div>
    <div class="b2u-arrow"><i class="bi bi-arrow-right"></i></div>
    <div class="b2u-stage" id="stage-2">
        <div class="b2u-stage-num">02</div>
        <div class="b2u-stage-icon"><i class="bi bi-arrows-angle-contract"></i></div>
        <div class="b2u-stage-title">Mapping</div>
        <div class="b2u-stage-sub">BC-Contact → user-Felder</div>
        <div class="b2u-stage-metric" id="m-fetched">–<small> verarbeitet</small></div>
    </div>
    <div class="b2u-arrow"><i class="bi bi-arrow-right"></i></div>
    <div class="b2u-stage" id="stage-3">
        <div class="b2u-stage-num">03</div>
        <div class="b2u-stage-icon"><i class="bi bi-shuffle"></i></div>
        <div class="b2u-stage-title">Abgleich</div>
        <div class="b2u-stage-sub">anlegen · aktualisieren · unverändert</div>
        <div class="b2u-stage-metric" id="m-written">–<small> geschrieben</small></div>
    </div>
    <div class="b2u-arrow"><i class="bi bi-arrow-right"></i></div>
    <div class="b2u-stage" id="stage-4">
        <div class="b2u-stage-num">04</div>
        <div class="b2u-stage-icon"><i class="bi bi-people-fill"></i></div>
        <div class="b2u-stage-title">user-Tabelle</div>
        <div class="b2u-stage-sub">Alle Member gespeichert</div>
        <div class="b2u-stage-metric" id="m-done">–</div>
    </div>
</div>

<!-- Fortschritt -->
<div id="b2uProgressWrap" style="display:none;" class="mb-3">
    <div class="d-flex justify-content-between align-items-center mb-1">
        <small id="b2uPhase" class="text-muted fw-semibold">Starte…</small>
        <small id="b2uPct" class="text-muted"></small>
    </div>
    <div class="progress" style="height:10px;">
        <div id="b2uBar" class="progress-bar progress-bar-striped progress-bar-animated bg-danger" role="progressbar" style="width:0%"></div>
    </div>
    <div class="b2u-kpis mt-3">
        <div class="b2u-kpi ins"><div class="v" id="k-ins">0</div><div class="l">neu angelegt</div></div>
        <div class="b2u-kpi upd"><div class="v" id="k-upd">0</div><div class="l">aktualisiert</div></div>
        <div class="b2u-kpi unc"><div class="v" id="k-unc">0</div><div class="l">unverändert</div></div>
        <div class="b2u-kpi err"><div class="v" id="k-err">0</div><div class="l">Fehler</div></div>
    </div>
</div>

<!-- Ergebnis / Report -->
<div id="b2uReport"></div>

<div class="text-muted mt-3" style="font-size:.78rem;">
    <i class="bi bi-info-circle me-1"></i>
    <strong>Vorschau</strong> schreibt nichts — sie zeigt nur, was <em>angelegt</em> oder <em>aktualisiert</em> würde.
    <strong>Migration starten</strong> übernimmt: unbekannte Member werden angelegt, bekannte nur in geänderten Feldern
    aktualisiert (Passwort bleibt unangetastet, leere BC-Werte überschreiben lokale Daten nicht).
    <br>
    <i class="bi bi-arrow-repeat me-1"></i>
    <strong>Seitenweise &amp; wiederaufnehmbar:</strong> Die Member werden in Blöcken à 500 verarbeitet. Bei einer
    kurzen Störung wird der Block automatisch wiederholt — es geht nichts verloren, bereits übertragene Member
    werden als „unverändert" erkannt. Nach einem Reload setzt die Anzeige einen laufenden Vorgang fort. Für den
    unbeaufsichtigten Lauf am Stück gibt es zusätzlich <code>bc2usersync.php?action=cron&amp;token=&lt;BC_CRON_TOKEN&gt;</code>.
</div>

<?php
$hDb      = getDb();
$hQ       = trim((string)($_GET['hq'] ?? ''));
$hRunId   = (int)($_GET['run'] ?? 0);
$hAct     = (string)($_GET['act'] ?? '');
$hPage    = max(1, (int)($_GET['p'] ?? 1));
$hMemNo   = trim((string)($_GET['member_no'] ?? ''));
$hMemMail = trim((string)($_GET['member_email'] ?? ''));
$hActions = ['insert' => ['neu angelegt', 'success'], 'update' => ['aktualisiert', 'primary'], 'unchanged' => ['unverändert', 'secondary'],
             'skip_nonmember' => ['kein Mitglied', 'warning'], 'error' => ['Fehler', 'danger']];
if (!array_key_exists($hAct, $hActions)) $hAct = '';

$hBadge = static function (string $a) use ($hActions): string {
    [$l, $c] = $hActions[$a] ?? [$a, 'secondary'];
    return '<span class="badge bg-' . $c . '-subtle text-' . $c . '-emphasis border">' . e($l) . '</span>';
};
$hMode = static fn(array $r): string => ($r['mode'] === 'execute' ? 'Migration' : 'Vorschau') . ' · ' . e($r['trigger_src']);
$hMemberLink = static function (array $i): string {
    return 'bc2usersync.php?member_no=' . rawurlencode((string)($i['bc_no'] ?? '')) . '&member_email=' . rawurlencode((string)($i['email'] ?? '')) . '#history';
};
$hChanges = static function (array $i): string {
    $ch = json_decode((string)($i['changes_json'] ?? ''), true);
    if ($i['action'] === 'error') return '<span class="text-danger small">' . e((string)$i['error']) . '</span>';
    if (!is_array($ch) || !$ch) return '<span class="text-muted">–</span>';
    $out = [];
    foreach ($ch as $f => $v) {
        $alt = $v['alt'] ?? null;
        $out[] = '<div><code>' . e((string)$f) . '</code>: '
            . ($alt !== null ? '<span class="text-danger text-decoration-line-through">' . e((string)$alt) . '</span> → ' : '')
            . '<span class="text-success">' . e((string)($v['neu'] ?? '')) . '</span></div>';
    }
    return '<div class="small">' . implode('', $out) . '</div>';
};
?>
<div id="history" class="card mt-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span class="fw-semibold"><i class="bi bi-clock-history me-1"></i>Migrations-Historie</span>
        <form method="get" action="bc2usersync.php#history" class="d-flex gap-2">
            <input type="text" name="hq" value="<?= e($hQ) ?>" class="form-control form-control-sm" style="min-width:260px;"
                   placeholder="E-Mail, Mitgliedsnummer oder UID">
            <button class="btn btn-sm btn-primary"><i class="bi bi-search"></i></button>
            <?php if ($hQ !== '' || $hRunId || $hMemNo !== '' || $hMemMail !== ''): ?>
                <a href="bc2usersync.php#history" class="btn btn-sm btn-outline-secondary">Übersicht</a>
            <?php endif; ?>
        </form>
    </div>
    <div class="card-body">
    <?php if ($hMemNo !== '' || $hMemMail !== ''): ?>
        <?php $hist = b2uHistMember($hDb, $hMemNo, $hMemMail); ?>
        <h6 class="mb-1">Historie Mitglied
            <?php if ($hMemNo !== ''): ?><code><?= e($hMemNo) ?></code><?php endif; ?>
            <?php if ($hMemMail !== ''): ?><span class="text-muted"><?= e($hMemMail) ?></span><?php endif; ?>
        </h6>
        <div class="small text-muted mb-3">
            <?= count($hist) ?> Einträge in <?= count(array_unique(array_column($hist, 'run_id'))) ?> Läufen
            <?php if ($hMemMail !== ''): ?> · <a href="history.php?q=<?= urlencode($hMemMail) ?>&field=email">Deep-Dive</a><?php endif; ?>
        </div>
        <?php if (!$hist): ?>
            <div class="text-muted small">Keine Einträge gefunden.</div>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>Lauf</th><th>Zeitpunkt</th><th>Art</th><th>BC-Nr.</th><th>E-Mail</th><th>UID</th><th>Aktion</th><th>Änderungen</th></tr></thead>
            <tbody>
            <?php foreach ($hist as $i): ?>
                <tr>
                    <td><a href="bc2usersync.php?run=<?= (int)$i['run_id'] ?>#history">#<?= (int)$i['run_id'] ?></a></td>
                    <td class="text-nowrap small"><?= e((string)$i['started_at']) ?></td>
                    <td class="small"><?= $hMode($i) ?></td>
                    <td><code><?= e((string)$i['bc_no']) ?></code></td>
                    <td class="small"><?= e((string)$i['email']) ?></td>
                    <td class="small"><?= $i['uid'] !== null ? (int)$i['uid'] : '–' ?></td>
                    <td><?= $hBadge((string)$i['action']) ?></td>
                    <td><?= $hChanges($i) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>

    <?php elseif ($hQ !== ''): ?>
        <?php $hits = b2uHistSearch($hDb, $hQ); ?>
        <h6 class="mb-3">Suche „<?= e($hQ) ?>“ <span class="text-muted small">(<?= count($hits) ?><?= count($hits) >= 300 ? '+' : '' ?> Treffer)</span></h6>
        <?php if (!$hits): ?>
            <div class="text-muted small">Keine Treffer in der Migrations-Historie.</div>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>Lauf</th><th>Zeitpunkt</th><th>Art</th><th>BC-Nr.</th><th>E-Mail</th><th>Aktion</th><th>Änderungen</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($hits as $i): ?>
                <tr>
                    <td><a href="bc2usersync.php?run=<?= (int)$i['run_id'] ?>#history">#<?= (int)$i['run_id'] ?></a></td>
                    <td class="text-nowrap small"><?= e((string)$i['started_at']) ?></td>
                    <td class="small"><?= $hMode($i) ?></td>
                    <td><code><?= e((string)$i['bc_no']) ?></code></td>
                    <td class="small"><?= e((string)$i['email']) ?></td>
                    <td><?= $hBadge((string)$i['action']) ?></td>
                    <td><?= $hChanges($i) ?></td>
                    <td><a class="btn btn-sm btn-outline-secondary" href="<?= e($hMemberLink($i)) ?>" title="Gesamte Historie"><i class="bi bi-person-lines-fill"></i></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>

    <?php elseif ($hRunId > 0 && ($hRun = b2uHistRun($hDb, $hRunId))): ?>
        <?php $items = b2uHistRunItems($hDb, $hRunId, $hAct, '', $hPage); $pages = max(1, (int)ceil($items['total'] / 100)); ?>
        <h6 class="mb-1">Lauf #<?= $hRunId ?> <span class="text-muted small"><?= $hMode($hRun) ?> · <?= e((string)$hRun['started_at']) ?>
            · <?= e((string)$hRun['status']) ?> · <?= (int)$hRun['duration'] ?> s<?= $hRun['started_by'] ? ' · ' . e((string)$hRun['started_by']) : '' ?></span></h6>
        <div class="d-flex flex-wrap gap-2 my-3">
            <a href="bc2usersync.php?run=<?= $hRunId ?>#history" class="btn btn-sm <?= $hAct === '' ? 'btn-dark' : 'btn-outline-dark' ?>">Alle (<?= number_format((int)$hRun['fetched'], 0, ',', '.') ?>)</a>
            <?php foreach (['insert' => 'inserted', 'update' => 'updated', 'unchanged' => 'unchanged', 'skip_nonmember' => 'skipped_nonmember', 'error' => 'errors'] as $a => $col): ?>
                <a href="bc2usersync.php?run=<?= $hRunId ?>&act=<?= $a ?>#history"
                   class="btn btn-sm <?= $hAct === $a ? 'btn-' . $hActions[$a][1] : 'btn-outline-' . $hActions[$a][1] ?>">
                    <?= e($hActions[$a][0]) ?> (<?= number_format((int)$hRun[$col], 0, ',', '.') ?>)</a>
            <?php endforeach; ?>
        </div>
        <?php if (!$items['rows']): ?>
            <div class="text-muted small">Keine Einträge.</div>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-sm align-middle">
            <thead><tr><th>BC-Nr.</th><th>E-Mail</th><th>UID</th><th>Aktion</th><th>Änderungen</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($items['rows'] as $i): ?>
                <tr>
                    <td><code><?= e((string)$i['bc_no']) ?></code></td>
                    <td class="small"><?= e((string)$i['email']) ?></td>
                    <td class="small"><?= $i['uid'] !== null ? (int)$i['uid'] : '–' ?></td>
                    <td><?= $hBadge((string)$i['action']) ?></td>
                    <td><?= $hChanges($i) ?></td>
                    <td><a class="btn btn-sm btn-outline-secondary" href="<?= e($hMemberLink($i)) ?>" title="Gesamte Historie"><i class="bi bi-person-lines-fill"></i></a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if ($pages > 1): ?>
        <nav><ul class="pagination pagination-sm justify-content-center mb-0">
            <?php for ($pg = max(1, $hPage - 3); $pg <= min($pages, $hPage + 3); $pg++): ?>
                <li class="page-item <?= $pg === $hPage ? 'active' : '' ?>">
                    <a class="page-link" href="bc2usersync.php?run=<?= $hRunId ?>&act=<?= e($hAct) ?>&p=<?= $pg ?>#history"><?= $pg ?></a>
                </li>
            <?php endfor; ?>
        </ul><div class="text-center text-muted small mt-1">Seite <?= $hPage ?> von <?= $pages ?></div></nav>
        <?php endif; ?>
        <?php endif; ?>

    <?php else: ?>
        <?php $runs = b2uHistRuns($hDb); ?>
        <?php if (!$runs): ?>
            <div class="text-muted small">Noch keine Läufe protokolliert.</div>
        <?php else: ?>
        <div class="table-responsive"><table class="table table-sm table-hover align-middle mb-0">
            <thead><tr><th>#</th><th>Start</th><th>Art</th><th>Von</th><th>Status</th><th class="text-end">BC</th><th class="text-end">Neu</th>
                <th class="text-end">Aktualisiert</th><th class="text-end">Unverändert</th><th class="text-end">Fehler</th><th class="text-end">Dauer</th></tr></thead>
            <tbody>
            <?php foreach ($runs as $r): ?>
                <tr style="cursor:pointer" onclick="location.href='bc2usersync.php?run=<?= (int)$r['id'] ?>#history'">
                    <td><a href="bc2usersync.php?run=<?= (int)$r['id'] ?>#history">#<?= (int)$r['id'] ?></a></td>
                    <td class="text-nowrap small"><?= e((string)$r['started_at']) ?></td>
                    <td class="small"><?= $hMode($r) ?></td>
                    <td class="small"><?= e((string)($r['started_by'] ?? '')) ?></td>
                    <td><span class="badge bg-<?= ['done' => 'success', 'running' => 'info', 'aborted' => 'secondary'][$r['status']] ?? 'secondary' ?>"><?= e((string)$r['status']) ?></span></td>
                    <td class="text-end"><?= number_format((int)$r['total_bc'], 0, ',', '.') ?></td>
                    <td class="text-end text-success"><?= number_format((int)$r['inserted'], 0, ',', '.') ?></td>
                    <td class="text-end text-primary"><?= number_format((int)$r['updated'], 0, ',', '.') ?></td>
                    <td class="text-end text-muted"><?= number_format((int)$r['unchanged'], 0, ',', '.') ?></td>
                    <td class="text-end text-danger"><?= number_format((int)$r['errors'], 0, ',', '.') ?></td>
                    <td class="text-end small"><?= (int)$r['duration'] ?> s</td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php endif; ?>
    <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var csrf = <?= json_encode(csrfToken()) ?>;
    var elPrev = document.getElementById('b2uPreview');
    var elExec = document.getElementById('b2uExecute');
    var elDeltaPrev = document.getElementById('b2uDeltaPreview');
    var elDeltaExec = document.getElementById('b2uDeltaExecute');
    var wrap   = document.getElementById('b2uProgressWrap');
    var bar    = document.getElementById('b2uBar');
    var phase  = document.getElementById('b2uPhase');
    var pct    = document.getElementById('b2uPct');
    var report = document.getElementById('b2uReport');
    var stages = [1,2,3,4].map(function(n){ return document.getElementById('stage-'+n); });
    var done     = false;
    var runToken = 0;

    var nf = function(n){ return (n|0).toLocaleString('de-DE'); };
    function esc(s){ var d=document.createElement('div'); d.textContent=(s==null?'':String(s)); return d.innerHTML; }
    function setStage(n, cls){ stages.forEach(function(s,i){ if(i < n) s.classList.add('done'); }); if(stages[n]) { stages[n].classList.remove('done'); stages[n].classList.add('active'); } }
    function resetStages(){ stages.forEach(function(s){ s.classList.remove('active','done'); }); }
    function setBar(p, indet){ bar.style.width=(indet?100:p)+'%'; bar.classList.toggle('progress-bar-animated', indet || p<100); }
    function buttons(dis){ [elPrev, elExec, elDeltaPrev, elDeltaExec].forEach(function(b){ b.disabled=dis; }); }

    function run(mode){
        var isExecute = mode === 'execute' || mode === 'delta_execute';
        var isDelta = mode === 'delta_preview' || mode === 'delta_execute';
        if (isExecute && !confirm((isDelta ? 'Geänderte BC-Member' : 'Alle BC-Member')+' jetzt in die user-Tabelle migrieren?\n\nUnbekannte werden angelegt, bekannte nur in geänderten Feldern aktualisiert.\nDer Lauf verarbeitet die Member seitenweise und ist jederzeit wiederaufnehmbar.')) return;
        report.innerHTML = '';
        resetStages();
        wrap.style.display = '';
        phase.textContent = 'Starte…';
        pct.textContent = '';
        setBar(0, true);
        ['k-ins','k-upd','k-unc','k-err'].forEach(function(id){ document.getElementById(id).textContent='0'; });
        ['m-total','m-fetched','m-written','m-done'].forEach(function(id){ setMetric(id, '…'); });
        buttons(true);
        setStage(0);
        done = false; runToken++;
        var myToken = runToken;

        post('start', {mode:mode}).then(function(j){
            if (myToken !== runToken) return;
            if (!j || j.ok === false){ phase.textContent = 'Fehler: '+((j&&j.error)||'unbekannt'); setBar(0,false); buttons(false); return; }
            handle(j);
            loop(myToken, 0);
        }).catch(function(){
            if (myToken !== runToken) return;
            phase.textContent = 'Start fehlgeschlagen — bitte erneut versuchen.'; setBar(0,false); buttons(false);
        });
    }

    // Verkettete Steps: jeder Step ist ein kurzer Request. Fehler → Retry mit Backoff,
    // Cursor bleibt serverseitig stehen (idempotent), es geht nichts verloren.
    function loop(token, retries){
        if (token !== runToken || done) return;
        post('step', {}).then(function(j){
            if (token !== runToken) return;
            if (j && j.ok === false){
                if (j.retry){
                    var wait = Math.min(8000, 1500 * Math.pow(2, retries));
                    phase.textContent = 'Kurze Störung — wiederhole in '+Math.round(wait/1000)+' s… ('+((j.error)||'')+')';
                    setTimeout(function(){ loop(token, retries+1); }, wait);
                } else {
                    phase.textContent = 'Fehler: '+((j.error)||'unbekannt'); setBar(0,false); buttons(false);
                }
                return;
            }
            handle(j);
            if (j.phase === 'done') return;
            setTimeout(function(){ loop(token, 0); }, 0);   // nächste Seite
        }).catch(function(){
            if (token !== runToken) return;
            var wait = Math.min(8000, 1500 * Math.pow(2, retries));
            phase.textContent = 'Verbindung kurz weg — wiederhole in '+Math.round(wait/1000)+' s…';
            setTimeout(function(){ loop(token, retries+1); }, wait);
        });
    }

    function post(action, extra){
        var body = 'csrf_token='+encodeURIComponent(csrf);
        for (var k in extra) body += '&'+encodeURIComponent(k)+'='+encodeURIComponent(extra[k]);
        return fetch('bc2usersync.php?action='+action, {
            method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:body, cache:'no-store'
        }).then(function(r){ return r.json(); });
    }

    function setMetric(id, txt){ var e=document.getElementById(id); e.innerHTML = txt; }

    function handle(m){
        if (!m || !m.phase) return;
        if (m.total>0) setMetric('m-total', nf(m.total)+'<small> Member</small>');
        if (m.phase === 'running'){
            setStage(2);
            var p = m.total>0 ? Math.min(100, Math.round((m.fetched||0)/m.total*100)) : 0;
            setBar(p, !m.total);
            pct.textContent = nf(m.fetched||0)+(m.total?(' / '+nf(m.total)):'')+' ('+p+'%)';
            phase.textContent = (m.delta ? 'Delta-' : '')+((m.mode==='execute')?'Migration':'Vorschau')+' läuft…';
            document.getElementById('k-ins').textContent = nf(m.inserted);
            document.getElementById('k-upd').textContent = nf(m.updated);
            document.getElementById('k-unc').textContent = nf(m.unchanged);
            document.getElementById('k-err').textContent = nf(m.errors);
            setMetric('m-fetched', nf(m.fetched||0)+'<small> verarbeitet</small>');
            setMetric('m-written', nf((m.inserted|0)+(m.updated|0))+'<small> geschrieben</small>');
        } else if (m.phase === 'error'){
            phase.textContent = 'Fehler: '+(m.error||'unbekannt'); setBar(0,false); buttons(false);
        } else if (m.phase === 'done'){
            if (done) return;
            done = true; buttons(false);
            setBar(100,false);
            stages.forEach(function(s){ s.classList.remove('active'); s.classList.add('done'); });
            setMetric('m-fetched', nf(m.fetched||m.total)+'<small> verarbeitet</small>');
            setMetric('m-written', nf((m.inserted|0)+(m.updated|0))+'<small> geschrieben</small>');
            setMetric('m-done', '<i class="bi bi-check-circle-fill text-success"></i>');
            phase.textContent = (m.delta ? 'Delta-' : '')+((m.mode==='execute')?'Migration abgeschlossen':'Vorschau abgeschlossen')+' in '+m.duration+' s';
            report.innerHTML = renderReport(m);
            setTimeout(function(){ wrap.style.display='none'; }, 400);
        }
    }

    function renderReport(m){
        var exec = (m.mode === 'execute');
        var delta = !!m.delta;
        var rows = (m.sample||[]).map(function(d){
            var badge = d.action==='insert'
                ? '<span class="badge bg-success-subtle text-success-emphasis border">neu angelegt</span>'
                : '<span class="badge bg-primary-subtle text-primary-emphasis border">aktualisiert</span>';
            var flds = (d.fields&&d.fields.length)? esc(d.fields.join(', ')) : '<span class="text-muted">–</span>';
            return '<tr><td><code>'+esc(d.key)+'</code></td><td>'+esc(d.email||'–')+'</td><td>'+badge+'</td><td>'+flds+'</td></tr>';
        }).join('');
        var feed = rows
            ? '<div class="b2u-feed"><table class="table table-sm table-hover align-middle"><thead><tr><th>BC-Nr.</th><th>E-Mail</th><th>Aktion</th><th>Felder</th></tr></thead><tbody>'+rows+'</tbody></table></div>'
              + '<div class="text-muted mt-1" style="font-size:.74rem;">Stichprobe der ersten '+((m.sample||[]).length)+' Anlagen/Änderungen.</div>'
            : '<div class="text-muted small">Keine Anlagen oder Änderungen in diesem Lauf.</div>';

        var errList = m.errorList||[];
        var errHtml='';
        if (m.delta_requested && !delta) {
            errHtml += '<div class="alert alert-info py-2 mt-3" style="font-size:.82rem;">Noch kein erfolgreicher Vollabgleich vorhanden; dieser angeforderte Delta-Lauf wurde sicher als Vollabgleich ausgeführt.</div>';
        }
        if (errList.length){
            errHtml += '<div class="alert alert-danger py-2 mt-3" style="font-size:.82rem;"><div class="fw-semibold mb-1"><i class="bi bi-x-octagon me-1"></i>'+nf(m.errors)+' Fehler (Auszug)</div><ul class="mb-0">'
                + errList.map(function(e){ return '<li><code>'+esc(e.key)+'</code>: '+esc(e.error)+'</li>'; }).join('') + '</ul></div>';
        }

        var head = (delta ? '<i class="bi bi-lightning me-1"></i>Delta · ' : '') + (exec
            ? '<i class="bi bi-check2-circle me-1"></i>Migration abgeschlossen'
            : '<i class="bi bi-eye me-1"></i>Vorschau (noch nichts gespeichert)');
        var goal = exec
            ? '<div class="help-tip" style="background:#f0fdf4;border-left:3px solid #16a34a;border-radius:0 6px 6px 0;padding:.65rem .9rem;font-size:.83rem;color:#166534;margin-top:.75rem;"><i class="bi bi-check-circle me-1"></i>'+(delta ? nf(m.total)+' BC-Member im Delta-Fenster wurden abgeglichen.' : 'Alle '+nf(m.total)+' BC-Member sind jetzt in der user-Tabelle (neu angelegt oder aktualisiert).')+'</div>'
            : '';

        return '<div class="card"><div class="card-body">'
            + '<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">'
            + '<div class="fw-bold">'+head+'</div>'
            + '<div class="text-muted small">BC-Member: <strong>'+nf(m.total)+'</strong> · Dauer: <strong>'+m.duration+' s</strong>'
            + (m.run_id ? ' · <a href="bc2usersync.php?run='+(m.run_id|0)+'#history">Lauf #'+(m.run_id|0)+' in der Historie</a>' : '')
            + '</div>'
            + '</div>'
            + '<div class="b2u-kpis">'
            + '<div class="b2u-kpi ins"><div class="v">'+nf(m.inserted)+'</div><div class="l">neu angelegt</div></div>'
            + '<div class="b2u-kpi upd"><div class="v">'+nf(m.updated)+'</div><div class="l">aktualisiert</div></div>'
            + '<div class="b2u-kpi unc"><div class="v">'+nf(m.unchanged)+'</div><div class="l">unverändert</div></div>'
            + '<div class="b2u-kpi err"><div class="v">'+nf(m.errors)+'</div><div class="l">Fehler</div></div>'
            + '</div>'
            + goal
            + '<div class="mt-3">'+feed+'</div>'
            + errHtml
            + '</div></div>';
    }

    elPrev.addEventListener('click', function(){ run('preview'); });
    elExec.addEventListener('click', function(){ run('execute'); });
    elDeltaPrev.addEventListener('click', function(){ run('delta_preview'); });
    elDeltaExec.addEventListener('click', function(){ run('delta_execute'); });

    // Läuft bereits eine Migration (Fenster gewechselt / neu geladen)? → fortsetzen.
    fetch('bc2usersync.php?action=status', {cache:'no-store'})
      .then(function(r){ return r.json(); })
      .then(function(s){
          if (s && s.running && s.phase === 'running'){
              wrap.style.display=''; buttons(true); done=false; runToken++;
              handle(s); loop(runToken, 0);
          }
      }).catch(function(){});
})();
</script>

<?php layoutEnd(); ?>
