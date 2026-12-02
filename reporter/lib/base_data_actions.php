<?php
/** Actions share the existing recovery checks and the ordinary BC sync lock. */
require_once __DIR__ . '/shopping_audit.php';
require_once __DIR__ . '/shopping_recovery.php';
require_once __DIR__ . '/shopping_recovery_runtime.php';

function bdActionRows(PDO $db, string $sql, array $args): array
{
    $q = $db->prepare($sql);
    $q->execute($args);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function bdPerformOrderAction(PDO $db, string $kind, string $key, string $mode, string $actor, ?callable $send = null): string
{
    if (!in_array($mode, ['bc', 'z2'], true) || !in_array($kind, ['session', 'ident', 'z2'], true) || $key === '' || strlen($key) > 255) {
        throw new RuntimeException('Ungültige Auswahl.');
    }
    $ident = $key;
    if ($kind === 'session') {
        $heads = bdActionRows($db, 'SELECT * FROM shoppingsession WHERE sessionid=? AND BINARY sessionid=BINARY ? ORDER BY `timestamp` DESC,id DESC', [$key, $key]);
        $candidates = ShoppingAudit::candidates($heads);
        if (!$heads) throw new RuntimeException('Shopping-Session nicht mehr vorhanden.');
        if (!$candidates && $mode !== 'z2') throw new RuntimeException('Keine gültige Bestellnummer vorhanden.');
        $existing = !$candidates ? [] : bdActionRows($db, 'SELECT DISTINCT identifikation FROM z2 WHERE identifikation IN ('.implode(',', array_fill(0, count($candidates), '?')).')', $candidates);
        if ($mode === 'z2') {
            if ($existing) throw new RuntimeException('z2 bereits vorhanden; keine doppelte Anlage.');
            $cached = ['kind'=>'session', 'state'=>$candidates?'missing_order':'open', 'sid'=>$key,
                'numbers'=>array_values(array_unique(array_map('strval', array_filter(array_column($heads, 'ordernumber'), static fn($n)=>(int)$n>0))))];
            $service = new ShoppingRecovery($db);
            $service->ensureSchema();
            $plan = $service->plan($cached, false, false, !$candidates);
            $row = $candidates ? $service->create($cached, $plan['fingerprint'], $actor)
                : $service->createCart($cached, $plan['fingerprint'], $actor);
            return 'z2 angelegt: '.$row['identifikation'].'. BC-Übertragung steht aus.';
        }
        if (count($existing) !== 1) throw new RuntimeException('Keine eindeutige z2-Bestellung vorhanden. Zuerst als z2 anlegen bzw. Zuordnung prüfen.');
        $ident = (string)$existing[0]['identifikation'];
    } elseif ($mode === 'z2') {
        throw new RuntimeException('Diese Bestellung ist bereits in z2 vorhanden.');
    } elseif ($kind === 'z2') {
        $rows = bdActionRows($db, 'SELECT identifikation FROM z2 WHERE id=?', [$key]);
        $ident = trim((string)($rows[0]['identifikation'] ?? ''));
    }
    if ($ident === '') throw new RuntimeException('Identifikation fehlt. Bitte zuerst die z2-Bestellung korrigieren.');
    $ids = array_column(bdActionRows($db, 'SELECT id FROM z2 WHERE identifikation=?', [$ident]), 'id');
    if (!$ids) throw new RuntimeException('Bestellung nicht mehr vorhanden.');
    $before = (int)$db->query('SELECT COALESCE(MAX(id),0) FROM orderstatus')->fetchColumn();
    ($send ?? static fn(array $row) => ShoppingRecoveryRuntime::sendBc($row, true))(['identifikation'=>$ident]);
    // Only new receipts from this run count, never a historic successful transfer.
    $confirmed = bdActionRows($db, 'SELECT DISTINCT order_id FROM orderstatus WHERE id>? AND http_code>=200 AND http_code<300 AND order_id IN ('.implode(',', array_fill(0, count($ids), '?')).')', [$before, ...$ids]);
    if (count($confirmed) !== count($ids)) throw new RuntimeException('BC-Ergebnis unklar: '.count($confirmed).' von '.count($ids).' Positionen bestätigt. Verlauf prüfen, bevor erneut übertragen wird.');
    return 'BC bestätigt alle '.count($ids).' Positionen.';
}

function bdHandleOrderAction(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !is_string($_POST['csrf_token'] ?? null) || !verifyCsrf()) {
        http_response_code(403);
        echo json_encode(['error'=>'Anmeldung oder Formular abgelaufen.']);
        return;
    }
    $actor = (string)($_SESSION['admin_user'] ?? 'admin');
    session_write_close();
    @set_time_limit(330);
    ignore_user_abort(true);
    try {
        foreach (['kind','key','mode'] as $field) if (!is_string($_POST[$field] ?? null)) throw new RuntimeException('Ungültige Auswahl.');
        $message = bdPerformOrderAction(getDb(), $_POST['kind'], $_POST['key'], $_POST['mode'], $actor);
        echo json_encode(['ok'=>true, 'message'=>$message], JSON_INVALID_UTF8_SUBSTITUTE);
    } catch (Throwable $e) {
        http_response_code(409);
        error_log('Base data action: '.get_class($e).' code='.$e->getCode());
        echo json_encode(['error'=>$e instanceof PDOException ? 'Datenbankprüfung fehlgeschlagen. Bitte Verlauf prüfen.' : $e->getMessage()], JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

function bdOrderActionsScript(string $csrf): void
{
    ?>
    <script>
    (() => {
        const csrf = <?= json_encode($csrf, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
        let busy = false;
        let listsLoading = false;
        const sections = () => [...document.querySelectorAll('.bd-problem-section')];
        function update() {
            sections().forEach(section => {
                const boxes = [...section.querySelectorAll('.bd-select')];
                const n = boxes.filter(b => b.checked).length;
                const label = section.querySelector('.bd-selected');
                if (!label) return;
                label.textContent = n + ' ausgewählt';
                const all = section.querySelector('.bd-all');
                all.checked = n > 0 && n === boxes.length;
                all.indeterminate = n > 0 && n < boxes.length;
                [all, ...boxes].forEach(b => b.disabled = busy);
                section.querySelectorAll('.bd-bulk').forEach(b => b.disabled = busy || listsLoading || n === 0 || n > 50);
                if (n > 50) label.textContent += ' – maximal 50 pro Lauf';
            });
        }
        function initialize() {
        sections().forEach(section => {
            if (section.dataset.actionsReady) return;
            section.dataset.actionsReady = '1';
            section.querySelector('.bd-all')?.addEventListener('change', event => {
                section.querySelectorAll('.bd-select').forEach(b => b.checked = event.target.checked);
                update();
            });
            section.querySelectorAll('.bd-select').forEach(b => b.addEventListener('change', update));
            section.querySelectorAll('.bd-bulk').forEach(button => button.addEventListener('click', async () => {
                const boxes = [...section.querySelectorAll('.bd-select:checked')];
                if (busy || listsLoading || !boxes.length || boxes.length > 50) return;
                const mode = button.dataset.mode;
                if (!confirm(boxes.length + ' ausgewählte Bestellungen ' + (mode === 'bc' ? 'erneut an BC übertragen? Bereits übertragene Bestellungen werden erneut gesendet.' : 'als z2 anlegen? Die BC-Übertragung erfolgt separat.'))) return;
                busy = true; update();
                document.dispatchEvent(new CustomEvent('bd-actions-busy', {detail: true}));
                const progress = section.querySelector('.bd-progress');
                let done = 0;
                const completed = new Set();
                try {
                    for (const box of boxes) {
                        const token = box.dataset.kind + ':' + box.dataset.key;
                        const result = box.closest('tr').querySelector('.bd-result');
                        if (completed.has(token)) { box.checked = false; result.textContent = 'Bereits verarbeitet.'; continue; }
                        progress.textContent = done + '/' + boxes.length + ' abgeschlossen – Verarbeitung läuft …';
                        result.textContent = 'Läuft …';
                        try {
                            const response = await fetch('base_data.php?action=bulk_order', {
                                method: 'POST', credentials: 'same-origin',
                                body: new URLSearchParams({csrf_token: csrf, kind: box.dataset.kind, key: box.dataset.key, mode})
                            });
                            const data = await response.json();
                            if (!response.ok || !data.ok) throw new Error(data.error || 'Ergebnis unklar. Bitte Verlauf prüfen.');
                            result.textContent = data.message;
                            completed.add(token); box.checked = false; done++;
                        } catch (error) {
                            result.textContent = error.message || 'Verbindung unterbrochen. Ergebnis prüfen.';
                            throw error;
                        }
                    }
                    progress.textContent = done + ' Bestellungen verarbeitet. Listen zur Aktualisierung neu laden.';
                } catch (error) {
                    progress.textContent = 'Lauf gestoppt: ' + (error.message || 'Ergebnis unklar.') + ' Offene Auswahl bleibt erhalten.';
                } finally { busy = false; update(); document.dispatchEvent(new CustomEvent('bd-actions-busy', {detail: false})); }
            }));
        });
        update();
        }
        document.addEventListener('bd-lists-busy', event => { listsLoading = event.detail; update(); });
        document.addEventListener('bd-lists-loaded', initialize);
        initialize();
        window.addEventListener('beforeunload', event => { if (busy) { event.preventDefault(); event.returnValue = ''; } });
        update();
    })();
    </script>
    <?php
}

function bdCreateZ2Script(string $csrf): void
{
    ?>
    <script>
    (() => {
        const csrf = <?= json_encode($csrf, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
        const buttons = [...document.querySelectorAll('.bd-create-z2')];
        let busy = false;
        buttons.forEach(button => button.addEventListener('click', async () => {
            if (busy || button.dataset.done) return;
            if (!confirm('Shopping-Session ' + button.dataset.session + ' als z2-Bestellung anlegen? Ohne Bestellnummer wird eine neue vergeben. Alle aktuellen Positionen werden übernommen. Keine E-Mail; BC-Übertragung separat.')) return;
            busy = true; buttons.forEach(b => b.disabled = true);
            const result = button.parentElement.querySelector('.bd-create-result');
            result.textContent = 'Quelldaten prüfen und z2 anlegen …';
            try {
                const response = await fetch('base_data.php?action=bulk_order', {
                    method: 'POST', credentials: 'same-origin',
                    body: new URLSearchParams({csrf_token: csrf, kind: 'session', key: button.dataset.session, mode: 'z2'})
                });
                let data;
                try { data = await response.json(); } catch { throw new Error('Antwort unklar (HTTP ' + response.status + '). Liste neu laden und Ergebnis prüfen.'); }
                if (!response.ok || !data.ok) throw new Error(data.error || 'Anlage fehlgeschlagen.');
                result.textContent = data.message;
                buttons.filter(b => b.dataset.session === button.dataset.session).forEach(b => {
                    b.dataset.done = '1'; b.textContent = 'z2 angelegt';
                });
            } catch (error) { result.textContent = error.message; }
            finally { busy = false; buttons.forEach(b => b.disabled = !!b.dataset.done); }
        }));
        window.addEventListener('beforeunload', event => { if (busy) { event.preventDefault(); event.returnValue = ''; } });
    })();
    </script>
    <?php
}
