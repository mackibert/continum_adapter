<?php
/** Lazy problem-list definitions: only the requested query is executed. */
function bdProblemDefinitions(): array
{
    return [
        'orphanTrigger' => ['bg-danger', 'bi-exclamation-octagon',
        'Bestellung ausgelöst, aber nicht in z2', 'Ordernummer in shoppingsession vergeben, aber keine z2-Zeile — der Website-Schreibvorgang nach z2 blieb aus.',
        ['Session' => 'sessionid', 'Ordernr.' => 'ordernumber', 'E-Mail' => 'email', 'Zuletzt' => 't'], 'session',
            "SELECT s.sessionid, s.ordernumber, s.email, MAX(s.`timestamp`) AS t
         FROM `" . BD_SESS . "` s
         LEFT JOIN `" . BD_ORDER . "` z ON z.identifikation IN (s.ordernumber, CONCAT('B2020-',s.ordernumber), CONCAT('E2020-',s.ordernumber), CONCAT('V2020-',s.ordernumber))
         WHERE s.ordernumber NOT IN ('', '0') AND z.id IS NULL
         GROUP BY s.sessionid, s.ordernumber, s.email ORDER BY t DESC LIMIT 200"],
        'notSent' => ['bg-warning text-dark', 'bi-hourglass-split',
        'Nicht (erfolgreich) an BC übertragen', 'z2-Bestellung ohne erfolgreichen orderstatus (kein HTTP-Status 200–299) — Backlog/Fehler beim Sync.',
        ['Identifikation' => 'identifikation', 'Artikel' => 'artikel', 'E-Mail' => 'email', 'Angelegt' => 't'], 'ident',
            "SELECT z.identifikation, MIN(z.`timestamp`) AS t, COUNT(*) AS artikel, MAX(z.email) AS email
         FROM `" . BD_ORDER . "` z
         WHERE z.identifikation IS NOT NULL AND z.identifikation <> ''
         GROUP BY z.identifikation
         HAVING SUM(CASE WHEN EXISTS (SELECT 1 FROM `" . BD_STAT . "` os WHERE os.order_id=z.id AND os.http_code >= 200 AND os.http_code < 300) THEN 1 ELSE 0 END) = 0
         ORDER BY t DESC LIMIT 200"],
        'orphanOrder' => ['bg-warning text-dark', 'bi-link-45deg',
        'Verwaiste z2-Bestellung', 'z2-Zeilen ohne passende shoppingsession und ohne MANUELL-/CSV-Präfix.',
        ['Identifikation' => 'identifikation', 'Artikel' => 'artikel', 'E-Mail' => 'email', 'Angelegt' => 't'], 'ident',
            "SELECT z.identifikation, MIN(z.`timestamp`) AS t, COUNT(*) AS artikel, MAX(z.email) AS email
         FROM `" . BD_ORDER . "` z
         LEFT JOIN `" . BD_SESS . "` s ON z.identifikation IN (s.ordernumber, CONCAT('B2020-',s.ordernumber), CONCAT('E2020-',s.ordernumber), CONCAT('V2020-',s.ordernumber))
         WHERE s.id IS NULL AND z.identifikation IS NOT NULL AND z.identifikation <> ''
           AND z.identifikation NOT LIKE 'MANUELL-%' AND z.identifikation NOT LIKE 'CSV-%'
         GROUP BY z.identifikation ORDER BY t DESC LIMIT 200"],
        'noIdent' => ['bg-secondary', 'bi-question-circle',
        'z2 ohne Identifikation', 'Nicht sync-fähig, da Gruppierung/Übertragung über identifikation laufen.',
        ['z2-ID' => 'id', 'E-Mail' => 'email', 'Medium' => 'medium', 'Zeitpunkt' => 't'], 'z2',
            "SELECT id, `timestamp` AS t, email, medium, betrag
         FROM `" . BD_ORDER . "` WHERE identifikation IS NULL OR identifikation = ''
         ORDER BY id DESC LIMIT 200"],
        'flagDiverge' => ['bg-info text-dark', 'bi-flag',
        'Flag „transferred" ≠ tatsächliche Übertragung', 'z2.transferred = 1, aber kein erfolgreicher orderstatus (manuelles Flag divergiert vom Auto-Sync).',
        ['Identifikation' => 'identifikation', 'Artikel' => 'artikel', 'E-Mail' => 'email', 'Angelegt' => 't'], 'ident',
            "SELECT z.identifikation, MIN(z.`timestamp`) AS t, COUNT(*) AS artikel, MAX(z.email) AS email
         FROM `" . BD_ORDER . "` z
         WHERE z.transferred = 1 AND z.identifikation IS NOT NULL AND z.identifikation <> ''
         GROUP BY z.identifikation
         HAVING SUM(CASE WHEN EXISTS (SELECT 1 FROM `" . BD_STAT . "` os WHERE os.order_id=z.id AND os.http_code >= 200 AND os.http_code < 300) THEN 1 ELSE 0 END) = 0
         ORDER BY t DESC LIMIT 200"],
    ];
}

function bdHandleProblemList(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $key = $_GET['list'] ?? '';
    $definitions = bdProblemDefinitions();
    if (!is_string($key) || !isset($definitions[$key])) {
        http_response_code(400);
        echo json_encode(['error'=>'Unbekannte Liste.']);
        return;
    }
    session_write_close(); // A long read must not block other tabs or actions.
    try {
        $db = getDb();
        // Fail with a visible, retryable message before the proxy request expires.
        $version = (string)$db->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (stripos($version, 'MariaDB') !== false) $db->exec('SET SESSION max_statement_time=20');
        else $db->exec('SET SESSION MAX_EXECUTION_TIME=20000');
        [$badge, $icon, $title, $desc, $cols, $kind, $sql] = $definitions[$key];
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        ob_start();
        bdProblemSection($badge, $icon, $title, $desc, $rows, $cols, $kind);
        $html = ob_get_clean();
        echo json_encode(['html'=>$html, 'count'=>count($rows)], JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        error_log('Base data list '.$key.': '.get_class($e).' code='.$e->getCode());
        http_response_code(503);
        echo json_encode(['error'=>'Liste konnte nicht geladen werden (Zeitlimit oder Datenbankfehler). Bitte erneut versuchen; bei wiederholtem Fehler müssen Abfrage und Datenbankindizes geprüft werden.']);
    }
}

function bdProblemLoaderScript(): void
{
    ?>
    <script>
    (() => {
        let loading = false;
        let acting = false;
        function controls() {
            document.querySelectorAll('.bd-load-list').forEach(button => button.disabled = loading || acting);
        }
        document.addEventListener('bd-actions-busy', event => { acting = event.detail; controls(); });
        document.querySelectorAll('.bd-lazy-list').forEach(container => {
            const button = container.querySelector('.bd-load-list');
            const status = container.querySelector('.bd-load-status');
            button.addEventListener('click', async () => {
                if (loading || acting) return;
                if (container.querySelector('.bd-select:checked') && !confirm('Liste neu erstellen und die Auswahl dieser Liste verwerfen?')) return;
                loading = true; controls();
                document.dispatchEvent(new CustomEvent('bd-lists-busy', {detail: true}));
                status.textContent = 'Liste wird erstellt …';
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 30000);
                try {
                    const response = await fetch('base_data.php?action=problem_list&list=' + encodeURIComponent(container.dataset.list), {
                        credentials: 'same-origin', signal: controller.signal, headers: {'Accept':'application/json'}
                    });
                    if (!(response.headers.get('content-type') || '').includes('application/json')) throw new Error('Keine gültige Serverantwort. Bitte Anmeldung prüfen oder erneut versuchen.');
                    const data = await response.json();
                    if (!response.ok || typeof data.html !== 'string') throw new Error(data.error || 'Liste konnte nicht geladen werden.');
                    // Only server-rendered, escaped markup from our authenticated endpoint.
                    container.querySelector('.bd-list-content').innerHTML = data.html;
                    document.dispatchEvent(new Event('bd-lists-loaded'));
                    status.textContent = data.count >= 200 ? '200 Treffer angezeigt (Limit erreicht)' : data.count + ' Treffer';
                    button.textContent = 'Liste neu erstellen';
                } catch (error) {
                    status.textContent = error.name === 'AbortError' ? 'Zeitlimit erreicht. Bitte erneut versuchen.' : error.message;
                } finally {
                    clearTimeout(timeout); loading = false; controls();
                    document.dispatchEvent(new CustomEvent('bd-lists-busy', {detail: false}));
                }
            });
        });
    })();
    </script>
    <?php
}
