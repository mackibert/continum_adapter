<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

// KI-Datenassistent — nur für Administratoren (voller lesender DB-Zugriff)
requireLogin();
if (!isAdmin()) {
    setFlash('danger', 'Der KI-Bereich ist nur für Administratoren zugänglich.');
    header('Location: index.php?action=home');
    exit;
}

// ── Konfiguration ────────────────────────────────────────────────────────────
const KI_MODEL       = 'claude-opus-4-8';
const KI_MAX_ITER    = 8;      // maximale Abfrage-Runden pro Frage
const KI_MAX_ROWS    = 200;    // maximale Zeilen pro Abfrage an das Modell
const KI_MAX_TOKENS  = 8000;
const KI_API_TIMEOUT = 120;    // Sekunden pro API-Aufruf

// ── SQL-Sicherheit: nur lesende Abfragen zulassen ────────────────────────────
/**
 * Prüft, ob eine Abfrage ausschließlich lesend ist.
 * @return array{0:bool,1:string} [ok, bereinigteAbfrage|Fehlermeldung]
 */
function kiValidateReadOnly(string $sql): array {
    $s = trim($sql);
    $s = rtrim($s, "; \t\n\r");
    if ($s === '') return [false, 'Leere Abfrage.'];

    // String-Literale für die Schlüsselwort-Prüfung neutralisieren (verhindert
    // Falsch-Positive, wenn z. B. das Wort "update" in einem Textwert steht).
    $scan = preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "''", $s);
    $scan = preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '""', (string)$scan);
    $scan = (string)$scan;

    // Kommentare unterbinden (Verschleierung)
    if (preg_match('/(--|#|\/\*)/', $scan)) {
        return [false, 'Kommentare sind in Abfragen nicht erlaubt.'];
    }
    // Nur eine einzelne Anweisung
    if (strpos($scan, ';') !== false) {
        return [false, 'Nur eine einzelne Abfrage erlaubt (kein Semikolon).'];
    }
    // Erlaubtes Anfangs-Schlüsselwort
    if (!preg_match('/^\s*(with|select|show|describe|desc|explain)\b/i', $scan)) {
        return [false, 'Nur lesende Abfragen erlaubt (SELECT / WITH / SHOW / DESCRIBE / EXPLAIN).'];
    }
    // Verbotene Schlüsselwörter / gefährliche Muster
    $forbidden = [
        '\binsert\b', '\bupdate\b', '\bdelete\b', '\bdrop\b', '\balter\b',
        '\bcreate\b', '\btruncate\b', '\breplace\b', '\bgrant\b', '\brevoke\b',
        '\brename\b', '\bcall\b', '\block\b', '\bunlock\b', '\bhandler\b',
        '\bset\b', '\binto\s+(outfile|dumpfile)\b', '\bload_file\s*\(',
        '\bload\s+data\b', '\bmysql\s*\.\s*\w+', '\bsleep\s*\(', '\bbenchmark\s*\(',
    ];
    foreach ($forbidden as $re) {
        if (preg_match('/' . $re . '/i', $scan)) {
            return [false, 'Verbotenes Schlüsselwort/Muster in der Abfrage erkannt.'];
        }
    }
    return [true, $s];
}

/**
 * Führt eine geprüfte, lesende Abfrage in einer READ-ONLY-Transaktion aus.
 */
function kiRunSql(PDO $db, string $sql, int $maxRows = KI_MAX_ROWS): array {
    [$ok, $res] = kiValidateReadOnly($sql);
    if (!$ok) return ['error' => $res, 'sql' => $sql];
    $clean = $res;

    // Ausführungszeit begrenzen (MySQL: ms, MariaDB: Sekunden). Fehler ignorieren.
    try { $db->exec('SET SESSION max_execution_time=15000'); }
    catch (\Throwable) { try { $db->exec('SET SESSION max_statement_time=15'); } catch (\Throwable) {} }

    $inTx = false;
    try {
        $db->exec('START TRANSACTION READ ONLY');
        $inTx = true;
        $stmt = $db->query($clean);
        $rows = [];
        $truncated = false;
        $n = 0;
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if ($n >= $maxRows) { $truncated = true; break; }
            $rows[] = $row;
            $n++;
        }
        $db->exec('ROLLBACK');
        $inTx = false;
        return [
            'sql'       => $clean,
            'rows'      => $rows,
            'row_count' => count($rows),
            'truncated' => $truncated,
            'columns'   => $rows ? array_keys($rows[0]) : [],
        ];
    } catch (\Throwable $e) {
        if ($inTx) { try { $db->exec('ROLLBACK'); } catch (\Throwable) {} }
        return ['error' => $e->getMessage(), 'sql' => $clean];
    }
}

/** Ergebnis kompakt für das Modell aufbereiten (Zellen & Gesamtgröße begrenzt). */
function kiFormatResultForModel(array $exec): string {
    $rows = $exec['rows'] ?? [];
    $trunc = array_map(function ($r) {
        $o = [];
        foreach ($r as $k => $v) {
            $v = (string)($v ?? '');
            if (mb_strlen($v) > 400) $v = mb_substr($v, 0, 400) . '…';
            $o[$k] = $v;
        }
        return $o;
    }, $rows);
    $meta = 'Zeilen: ' . ($exec['row_count'] ?? 0) . (($exec['truncated'] ?? false) ? ' (auf ' . KI_MAX_ROWS . ' begrenzt)' : '');
    $json = json_encode($trunc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) $json = '[]';
    if (strlen($json) > 60000) $json = substr($json, 0, 60000) . '…(abgeschnitten)';
    return $meta . "\n" . $json;
}

/** Kompaktes Datenbankschema (Tabelle(Spalten)) als Kontext für das Modell. */
function kiSchemaSummary(PDO $db): string {
    // Pro Sitzung 10 Minuten cachen.
    if (!empty($_SESSION['ki_schema']) && !empty($_SESSION['ki_schema_ts'])
        && (time() - (int)$_SESSION['ki_schema_ts'] < 600)) {
        return (string)$_SESSION['ki_schema'];
    }
    try {
        $stmt = $db->query(
            "SELECT table_name AS t, column_name AS c
             FROM information_schema.columns
             WHERE table_schema = DATABASE()
             ORDER BY table_name, ordinal_position"
        );
        $tables = [];
        foreach ($stmt as $row) {
            $tables[(string)$row['t']][] = (string)$row['c'];
        }
        $lines = [];
        foreach ($tables as $t => $cols) {
            $lines[] = $t . '(' . implode(', ', $cols) . ')';
        }
        $schema = implode("\n", $lines);
        if (strlen($schema) > 40000) $schema = substr($schema, 0, 40000) . "\n…(Schema gekürzt)";
    } catch (\Throwable $e) {
        $schema = '(Schema konnte nicht geladen werden: ' . $e->getMessage() . ')';
    }
    $_SESSION['ki_schema']    = $schema;
    $_SESSION['ki_schema_ts'] = time();
    return $schema;
}

/** Systemprompt inkl. Domänen-Hinweisen und Schema. */
function kiSystemPrompt(PDO $db): string {
    $schema = kiSchemaSummary($db);
    return <<<TXT
Du bist der KI-Datenassistent des DHS Admin-Backends (Deutsche Herzstiftung e.V.).
Du hilfst Administratoren, Zusammenhänge in der MySQL/MariaDB-Datenbank zu verstehen
und auch komplizierte Auswertungen zu beantworten.

REGELN:
- Antworte immer auf Deutsch, präzise und faktenbasiert.
- Nutze IMMER das Werkzeug run_sql, um echte Daten abzufragen. Erfinde niemals Zahlen
  oder Datensätze. Wenn du etwas nicht per Abfrage belegen kannst, sage das.
- Es sind ausschließlich LESENDE Abfragen möglich (SELECT/WITH/SHOW/DESCRIBE/EXPLAIN).
  Änderungen an Daten sind technisch ausgeschlossen.
- Zerlege komplexe Fragen in mehrere Abfragen. Prüfe bei Unsicherheit zuerst die Struktur
  einer Tabelle (z. B. mit "DESCRIBE tabelle" oder einer kleinen SELECT-Stichprobe).
- Verwende LIMIT bei potenziell großen Ergebnismengen; für Kennzahlen COUNT/SUM/GROUP BY.
- Schlägt eine Abfrage fehl, analysiere den Fehler und korrigiere die Abfrage selbstständig.
- Erkläre am Ende den Zusammenhang verständlich und nenne konkrete Zahlen.
  Formatiere die Antwort mit Markdown (Überschriften, Listen, **fett**, Tabellen).

WICHTIGE DOMÄNEN-HINWEISE:
- Die stabile, eindeutige Identität eines Nutzers ist user.uid — NICHT user.id.
  Die Spalte id ist nicht eindeutig (mehrere Zeilen können id=0 oder dieselbe id haben).
- Verknüpfungen zwischen Tabellen laufen häufig über die E-Mail-Adresse (Spalte email) oder uid.
- Zentrale Tabellen (Auswahl): user (Mitglieder/Personen), reporter_transactions (Spenden),
  newsletter, consultation (Sprechstunde), useraction (Aktionen), mailer (E-Mail-Versand).
- Es gibt kein Telefonnummernfeld in der user-Tabelle.

DATENBANKSCHEMA (Format: tabelle(spalte1, spalte2, …)):
{$schema}
TXT;
}

// ── Ein API-Aufruf an Claude ─────────────────────────────────────────────────
function kiApiCall(string $apiKey, array $messages, string $system, ?array $tools): array {
    if (!function_exists('curl_init')) return ['error' => 'cURL nicht verfügbar.'];
    $body = [
        'model'         => KI_MODEL,
        'max_tokens'    => KI_MAX_TOKENS,
        'system'        => $system,
        'messages'      => $messages,
        'thinking'      => ['type' => 'adaptive'],
        'output_config' => ['effort' => 'high'],
    ];
    if ($tools !== null) $body['tools'] = $tools;

    $ch = curl_init('https://api.anthropic.com/v1/messages');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-api-key: ' . $apiKey,
            'anthropic-version: 2023-06-01',
        ],
        CURLOPT_TIMEOUT => KI_API_TIMEOUT,
    ]);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) return ['error' => 'cURL: ' . $err];
    $dec = json_decode((string)$resp, true);
    if ($code !== 200) return ['error' => 'API ' . $code . ': ' . ($dec['error']['message'] ?? substr((string)$resp, 0, 300))];
    return $dec;
}

/** Agentischer Loop: Frage → (run_sql)* → finale Antwort. */
function kiChat(string $apiKey, array $messages, string $system, PDO $db): array {
    $tools = [[
        'name'        => 'run_sql',
        'description' => 'Führt eine einzelne LESENDE SQL-Abfrage (SELECT/WITH/SHOW/DESCRIBE/EXPLAIN) '
                      . 'gegen die MySQL/MariaDB-Datenbank aus und gibt die Zeilen als JSON zurück. '
                      . 'Nutze dies, um echte Daten und Zusammenhänge zu ermitteln. '
                      . 'Schreiboperationen sind technisch nicht möglich.',
        'input_schema' => [
            'type'       => 'object',
            'properties' => [
                'query'   => ['type' => 'string', 'description' => 'Eine einzelne lesende SQL-Abfrage. Nutze LIMIT bei großen Ergebnismengen.'],
                'purpose' => ['type' => 'string', 'description' => 'Kurz auf Deutsch: was diese Abfrage beantworten soll.'],
            ],
            'required' => ['query'],
        ],
    ]];

    $trace = [];
    for ($i = 0; $i < KI_MAX_ITER; $i++) {
        $resp = kiApiCall($apiKey, $messages, $system, $tools);
        if (isset($resp['error'])) return ['error' => $resp['error'], 'trace' => $trace];

        $content = $resp['content'] ?? [];
        $stop    = $resp['stop_reason'] ?? '';
        // Assistant-Inhalt unverändert anhängen (bewahrt thinking- & tool_use-Blöcke).
        $messages[] = ['role' => 'assistant', 'content' => $content];

        if ($stop === 'tool_use') {
            $toolResults = [];
            foreach ($content as $block) {
                if (($block['type'] ?? '') !== 'tool_use') continue;
                if (($block['name'] ?? '') !== 'run_sql') {
                    $toolResults[] = ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'is_error' => true, 'content' => 'Unbekanntes Werkzeug.'];
                    continue;
                }
                $q       = (string)($block['input']['query'] ?? '');
                $purpose = (string)($block['input']['purpose'] ?? '');
                $exec    = kiRunSql($db, $q);
                $trace[] = [
                    'sql'       => $exec['sql'] ?? $q,
                    'purpose'   => $purpose,
                    'error'     => $exec['error'] ?? null,
                    'row_count' => $exec['row_count'] ?? null,
                    'truncated' => $exec['truncated'] ?? false,
                    'columns'   => $exec['columns'] ?? [],
                    'rows'      => $exec['rows'] ?? [],
                ];
                if (isset($exec['error'])) {
                    $toolResults[] = ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'is_error' => true, 'content' => 'FEHLER: ' . $exec['error']];
                } else {
                    $toolResults[] = ['type' => 'tool_result', 'tool_use_id' => $block['id'], 'content' => kiFormatResultForModel($exec)];
                }
            }
            if (!$toolResults) break;
            $messages[] = ['role' => 'user', 'content' => $toolResults];
            continue;
        }

        // Finale Antwort (end_turn / max_tokens / …)
        $text = '';
        foreach ($content as $block) {
            if (($block['type'] ?? '') === 'text') $text .= $block['text'];
        }
        return ['answer' => trim($text), 'trace' => $trace, 'model' => $resp['model'] ?? KI_MODEL];
    }

    // Iterationsgrenze erreicht → finalen Aufruf ohne Werkzeuge erzwingen.
    $messages[] = ['role' => 'user', 'content' => 'Bitte fasse die bisherigen Ergebnisse jetzt zu einer abschließenden Antwort zusammen (keine weiteren Abfragen).'];
    $resp = kiApiCall($apiKey, $messages, $system, null);
    if (isset($resp['error'])) return ['error' => $resp['error'], 'trace' => $trace];
    $text = '';
    foreach (($resp['content'] ?? []) as $block) {
        if (($block['type'] ?? '') === 'text') $text .= $block['text'];
    }
    return ['answer' => trim($text) ?: 'Die Analyse wurde nach mehreren Schritten abgeschlossen.', 'trace' => $trace, 'model' => $resp['model'] ?? KI_MODEL];
}

// ── AJAX: Frage stellen ──────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'ask' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if (!verifyCsrf()) { echo json_encode(['error' => 'CSRF-Fehler']); exit; }

    $apiKey = env('ANTHROPIC_API_KEY', '');
    if (!$apiKey) { echo json_encode(['error' => 'ANTHROPIC_API_KEY fehlt in .env']); exit; }

    $question = trim((string)($_POST['question'] ?? ''));
    if ($question === '') { echo json_encode(['error' => 'Bitte eine Frage eingeben.']); exit; }
    if (mb_strlen($question) > 4000) { echo json_encode(['error' => 'Frage zu lang.']); exit; }

    // Vorherige Konversation (nur Text-Turns) als Kontext.
    $history = json_decode((string)($_POST['history'] ?? '[]'), true);
    if (!is_array($history)) $history = [];
    $messages = [];
    foreach (array_slice($history, -12) as $h) {
        $role = ($h['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
        $text = trim((string)($h['text'] ?? ''));
        if ($text === '') continue;
        $messages[] = ['role' => $role, 'content' => $text];
    }
    // Erste Nachricht muss 'user' sein.
    if ($messages && $messages[0]['role'] !== 'user') array_shift($messages);
    $messages[] = ['role' => 'user', 'content' => $question];

    @set_time_limit(300);
    $db     = getDb();
    $system = kiSystemPrompt($db);
    $result = kiChat($apiKey, $messages, $system, $db);

    if (isset($result['error'])) {
        echo json_encode(['error' => $result['error'], 'trace' => $result['trace'] ?? []], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok'     => true,
        'answer' => $result['answer'],
        'trace'  => $result['trace'],
        'model'  => $result['model'] ?? KI_MODEL,
        'ts'     => date('d.m.Y H:i'),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// ── Hauptseite ───────────────────────────────────────────────────────────────
require_once __DIR__ . '/layout.php';

$examples = [
    'Wie viele Mitglieder haben in den letzten 12 Monaten gespendet, aber den Newsletter abbestellt?',
    'Zeige die 10 größten Spender der letzten 12 Monate mit Gesamtsumme.',
    'Welche Zusammenhänge gibt es zwischen Sprechstunden-Anfragen und Spendenverhalten?',
    'Wie verteilen sich die Mitglieder auf die Bundesländer bzw. PLZ-Regionen?',
];

layoutStart('KI-Assistent', 'ki', 'ki');
?>
<style>
    .ki-wrap { max-width: 960px; margin: 0 auto; }
    .ki-intro { background: linear-gradient(135deg,#fff,#fbfbfd); border:1px solid var(--dhs-gray); border-radius:14px; padding:1.25rem 1.5rem; margin-bottom:1rem; }
    .ki-intro h5 { color: var(--dhs-red); font-weight:700; margin-bottom:.35rem; }
    .ki-chat { display:flex; flex-direction:column; gap:1rem; margin-bottom:1.25rem; }
    .ki-msg { display:flex; gap:.75rem; }
    .ki-msg .ki-avatar { width:34px; height:34px; border-radius:9px; flex-shrink:0; display:flex; align-items:center; justify-content:center; font-size:1.05rem; }
    .ki-msg.user  .ki-avatar { background:#e9ecef; color:#444; }
    .ki-msg.ai    .ki-avatar { background:var(--dhs-red); color:#fff; }
    .ki-bubble { background:#fff; border:1px solid var(--dhs-gray); border-radius:12px; padding:.85rem 1.1rem; flex:1; min-width:0; }
    .ki-msg.user .ki-bubble { background:#f5f6fa; }
    .ki-bubble .ki-body { font-size:.92rem; line-height:1.65; word-break:break-word; }
    .ki-body h1,.ki-body h2,.ki-body h3 { font-size:1rem; font-weight:700; color:var(--dhs-red); margin:.8rem 0 .4rem; }
    .ki-body ul,.ki-body ol { margin:.4rem 0 .4rem 1.2rem; }
    .ki-body code { background:#f1f3f5; padding:.05rem .3rem; border-radius:4px; font-size:.85em; }
    .ki-body pre { background:#161b22; color:#c9d1d9; padding:.7rem .9rem; border-radius:8px; overflow-x:auto; font-size:.78rem; }
    .ki-body table { border-collapse:collapse; width:100%; margin:.5rem 0; font-size:.82rem; }
    .ki-body th,.ki-body td { border:1px solid var(--dhs-gray); padding:.25rem .5rem; text-align:left; }
    .ki-body th { background:#f5f6fa; }
    .ki-steps { margin-top:.7rem; border-top:1px dashed var(--dhs-gray); padding-top:.55rem; }
    .ki-steps > summary { cursor:pointer; font-size:.78rem; color:#6c757d; font-weight:600; user-select:none; }
    .ki-step { margin-top:.6rem; }
    .ki-step .ki-purpose { font-size:.78rem; color:#495057; margin-bottom:.25rem; }
    .ki-step pre.ki-sql { background:#0d1117; color:#79c0ff; padding:.55rem .8rem; border-radius:7px; font-size:.74rem; overflow-x:auto; margin:0 0 .35rem; white-space:pre-wrap; word-break:break-word; }
    .ki-step .ki-meta { font-size:.72rem; color:#6c757d; margin-bottom:.3rem; }
    .ki-step .ki-err  { color:#c0392b; font-size:.76rem; }
    .ki-res-wrap { max-height:240px; overflow:auto; border:1px solid var(--dhs-gray); border-radius:7px; }
    .ki-res-wrap table { border-collapse:collapse; width:100%; font-size:.74rem; }
    .ki-res-wrap th,.ki-res-wrap td { border:1px solid #eceef1; padding:.2rem .45rem; white-space:nowrap; }
    .ki-res-wrap th { background:#f5f6fa; position:sticky; top:0; }
    .ki-inputbar { position:sticky; bottom:0; background:var(--bs-body-bg); padding-top:.5rem; }
    .ki-inputbar .card { border-radius:14px; }
    #kiInput { resize:none; border:none; box-shadow:none; font-size:.95rem; }
    #kiInput:focus { box-shadow:none; }
    .ki-chip { font-size:.8rem; border:1px solid var(--dhs-gray); background:#fff; border-radius:20px; padding:.35rem .8rem; color:#444; cursor:pointer; transition:all .15s; }
    .ki-chip:hover { border-color:var(--dhs-red); color:var(--dhs-red); }
    .ki-spinner { display:flex; align-items:center; gap:.6rem; color:#6c757d; font-size:.85rem; }
    .ki-badge-ro { font-size:.7rem; background:#e6f4ea; color:#1e7e34; border:1px solid #bfe3cc; border-radius:20px; padding:.15rem .55rem; font-weight:600; }
</style>

<div class="ki-wrap">

    <div class="ki-intro">
        <h5><i class="bi bi-robot me-2"></i>KI-Datenassistent</h5>
        <p class="mb-2" style="font-size:.9rem;color:#555">
            Stellen Sie Fragen zu den Daten in natürlicher Sprache. Die KI ermittelt die Antwort,
            indem sie automatisch <strong>nur lesende</strong> Abfragen gegen die Datenbank ausführt
            und die Ergebnisse für Sie interpretiert — auch über komplexe Zusammenhänge hinweg.
        </p>
        <div class="d-flex align-items-center gap-2 flex-wrap">
            <span class="ki-badge-ro"><i class="bi bi-shield-check me-1"></i>Nur-Lesen · keine Datenänderung möglich</span>
            <span class="text-muted" style="font-size:.72rem">Modell: <?= e(KI_MODEL) ?></span>
        </div>
    </div>

    <div class="mb-3 d-flex gap-2 flex-wrap" id="kiChips">
        <?php foreach ($examples as $ex): ?>
        <button type="button" class="ki-chip" data-q="<?= e($ex) ?>"><?= e($ex) ?></button>
        <?php endforeach; ?>
    </div>

    <div class="ki-chat" id="kiChat"></div>

    <div class="ki-inputbar">
        <div class="card">
            <div class="card-body d-flex align-items-end gap-2 py-2">
                <textarea id="kiInput" class="form-control" rows="1" placeholder="Frage zu den Daten stellen … (Enter zum Senden, Shift+Enter für neue Zeile)"></textarea>
                <button id="kiSend" class="btn btn-primary" data-csrf="<?= e(csrfToken()) ?>">
                    <i class="bi bi-send-fill"></i>
                </button>
            </div>
        </div>
        <div class="text-muted mt-1" style="font-size:.7rem">
            <i class="bi bi-info-circle me-1"></i>Die Analyse kann bei komplexen Fragen 20–60 Sekunden dauern.
        </div>
    </div>

</div>

<?php ob_start(); ?>
(function () {
    const chatEl  = document.getElementById('kiChat');
    const inputEl = document.getElementById('kiInput');
    const sendBtn = document.getElementById('kiSend');
    const CSRF    = sendBtn.dataset.csrf;
    let history   = [];   // [{role:'user'|'assistant', text}]
    let busy      = false;

    // ── Mini-Markdown → HTML ──────────────────────────────────────────────
    function esc(s) {
        return String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }
    function inline(s) {
        s = esc(s);
        s = s.replace(/`([^`]+)`/g, (m,c) => '<code>' + c + '</code>');
        s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/(?<!\*)\*([^*]+)\*(?!\*)/g, '<em>$1</em>');
        return s;
    }
    function renderMd(text) {
        const lines = String(text).split('\n');
        let html = '', i = 0, inUl = false, inOl = false, inCode = false, code = '';
        const closeLists = () => { if (inUl){html+='</ul>';inUl=false;} if (inOl){html+='</ol>';inOl=false;} };
        // Tabellen-Erkennung
        function isTableSep(l){ return /^\s*\|?[-:\s|]+\|[-:\s|]+$/.test(l); }
        while (i < lines.length) {
            let line = lines[i];
            if (line.trim().startsWith('```')) {
                if (!inCode) { closeLists(); inCode = true; code = ''; }
                else { html += '<pre>' + esc(code) + '</pre>'; inCode = false; }
                i++; continue;
            }
            if (inCode) { code += (code?'\n':'') + line; i++; continue; }

            // Markdown-Tabelle
            if (line.indexOf('|') !== -1 && i+1 < lines.length && isTableSep(lines[i+1])) {
                closeLists();
                const parseRow = l => l.replace(/^\s*\|/,'').replace(/\|\s*$/,'').split('|').map(c=>c.trim());
                const headers = parseRow(line);
                i += 2;
                let t = '<table><thead><tr>' + headers.map(h=>'<th>'+inline(h)+'</th>').join('') + '</tr></thead><tbody>';
                while (i < lines.length && lines[i].indexOf('|') !== -1 && lines[i].trim() !== '') {
                    const cells = parseRow(lines[i]);
                    t += '<tr>' + cells.map(c=>'<td>'+inline(c)+'</td>').join('') + '</tr>';
                    i++;
                }
                t += '</tbody></table>';
                html += t; continue;
            }

            let m;
            if ((m = line.match(/^(#{1,4})\s+(.*)$/))) { closeLists(); html += '<h3>' + inline(m[2]) + '</h3>'; i++; continue; }
            if ((m = line.match(/^\s*[-*•]\s+(.*)$/)))  { if(!inUl){closeLists();html+='<ul>';inUl=true;} html += '<li>' + inline(m[1]) + '</li>'; i++; continue; }
            if ((m = line.match(/^\s*\d+\.\s+(.*)$/)))   { if(!inOl){closeLists();html+='<ol>';inOl=true;} html += '<li>' + inline(m[1]) + '</li>'; i++; continue; }
            if (line.trim() === '') { closeLists(); html += '<br>'; i++; continue; }
            closeLists(); html += '<div>' + inline(line) + '</div>'; i++;
        }
        if (inCode) html += '<pre>' + esc(code) + '</pre>';
        closeLists();
        return html;
    }

    // ── Trace (SQL-Schritte) rendern ──────────────────────────────────────
    function renderTrace(trace) {
        if (!trace || !trace.length) return '';
        let h = '<details class="ki-steps"><summary><i class="bi bi-braces"></i> '
              + trace.length + ' Datenbank-Abfrage' + (trace.length>1?'n':'') + ' anzeigen</summary>';
        trace.forEach((s, idx) => {
            h += '<div class="ki-step">';
            if (s.purpose) h += '<div class="ki-purpose"><strong>' + (idx+1) + '.</strong> ' + esc(s.purpose) + '</div>';
            h += '<pre class="ki-sql">' + esc(s.sql || '') + '</pre>';
            if (s.error) {
                h += '<div class="ki-err"><i class="bi bi-exclamation-triangle me-1"></i>' + esc(s.error) + '</div>';
            } else {
                h += '<div class="ki-meta">' + (s.row_count ?? 0) + ' Zeile(n)' + (s.truncated?' (begrenzt)':'') + '</div>';
                if (s.rows && s.rows.length) h += renderResultTable(s.columns, s.rows);
            }
            h += '</div>';
        });
        h += '</details>';
        return h;
    }
    function renderResultTable(cols, rows) {
        if (!cols || !cols.length) cols = Object.keys(rows[0] || {});
        const shown = rows.slice(0, 50);
        let t = '<div class="ki-res-wrap"><table><thead><tr>' + cols.map(c=>'<th>'+esc(c)+'</th>').join('') + '</tr></thead><tbody>';
        shown.forEach(r => {
            t += '<tr>' + cols.map(c=>{
                let v = r[c]; v = (v===null||v===undefined)?'':String(v);
                if (v.length > 120) v = v.slice(0,120)+'…';
                return '<td>'+esc(v)+'</td>';
            }).join('') + '</tr>';
        });
        t += '</tbody></table></div>';
        if (rows.length > 50) t += '<div class="text-muted" style="font-size:.7rem;padding:.2rem">… '+(rows.length-50)+' weitere Zeilen</div>';
        return t;
    }

    // ── Nachrichten-Bubbles ───────────────────────────────────────────────
    function addUser(text) {
        const el = document.createElement('div');
        el.className = 'ki-msg user';
        el.innerHTML = '<div class="ki-avatar"><i class="bi bi-person-fill"></i></div>'
                     + '<div class="ki-bubble"><div class="ki-body">' + esc(text).replace(/\n/g,'<br>') + '</div></div>';
        chatEl.appendChild(el);
        scroll();
    }
    function addAi() {
        const el = document.createElement('div');
        el.className = 'ki-msg ai';
        el.innerHTML = '<div class="ki-avatar"><i class="bi bi-robot"></i></div>'
                     + '<div class="ki-bubble"><div class="ki-body"></div></div>';
        chatEl.appendChild(el);
        scroll();
        return el.querySelector('.ki-body');
    }
    function scroll() { window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' }); }

    // ── Frage senden ──────────────────────────────────────────────────────
    async function ask(question) {
        if (busy || !question.trim()) return;
        busy = true; sendBtn.disabled = true; inputEl.disabled = true;
        document.getElementById('kiChips')?.remove();

        addUser(question);
        history.push({ role: 'user', text: question });
        inputEl.value = ''; autoGrow();

        const body = addAi();
        body.innerHTML = '<div class="ki-spinner"><span class="spinner-border spinner-border-sm"></span> Analysiere Daten … (kann etwas dauern)</div>';

        const fd = new FormData();
        fd.append('csrf_token', CSRF);
        fd.append('question', question);
        fd.append('history', JSON.stringify(history.slice(0, -1)));

        try {
            const r = await fetch('ki.php?action=ask', { method: 'POST', body: fd });
            const raw = await r.text();
            let data;
            try { data = JSON.parse(raw); }
            catch (e) { body.innerHTML = '<span class="text-danger">Ungültige Antwort: ' + esc(raw.substring(0,300)) + '</span>'; return; }

            if (data.error) {
                body.innerHTML = '<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>' + esc(data.error) + '</span>' + renderTrace(data.trace);
                return;
            }
            body.innerHTML = renderMd(data.answer) + renderTrace(data.trace)
                           + '<div class="text-muted mt-2" style="font-size:.68rem">' + esc(data.ts||'') + ' · ' + esc(data.model||'') + '</div>';
            history.push({ role: 'assistant', text: data.answer });
        } catch (err) {
            body.innerHTML = '<span class="text-danger">Netzwerkfehler: ' + esc(err.message) + '</span>';
        } finally {
            busy = false; sendBtn.disabled = false; inputEl.disabled = false;
            inputEl.focus(); scroll();
        }
    }

    // ── Eingabe-Verhalten ─────────────────────────────────────────────────
    function autoGrow() {
        inputEl.style.height = 'auto';
        inputEl.style.height = Math.min(inputEl.scrollHeight, 200) + 'px';
    }
    inputEl.addEventListener('input', autoGrow);
    inputEl.addEventListener('keydown', e => {
        if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); ask(inputEl.value); }
    });
    sendBtn.addEventListener('click', () => ask(inputEl.value));
    document.querySelectorAll('#kiChips .ki-chip').forEach(c => {
        c.addEventListener('click', () => ask(c.dataset.q));
    });
    inputEl.focus();
})();
<?php $js = ob_get_clean(); layoutEnd($js); ?>
