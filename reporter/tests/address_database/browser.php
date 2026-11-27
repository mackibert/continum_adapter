<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$source = file_get_contents(dirname(__DIR__, 2) . '/address_database.php');
$script = substr($source, strpos($source, '<script>') + 8);
$script = substr($script, 0, strpos($script, '</script>'));
$script = preg_replace('/<\?= json_encode\(csrfToken\(\).*?\?>/', '"test-csrf"', $script);
?>
<!doctype html><title>Importer browser regression tests</title><pre id="results">Running...</pre>
<script>
const importer = <?= json_encode($script, JSON_HEX_TAG | JSON_THROW_ON_ERROR) ?>;
(async () => {
    const results = [];
    const assert = (condition, message) => { if (!condition) throw new Error(message); };
    async function scenario(name, steps, options = {}) {
        const element = (disabled = false) => ({
            disabled, textContent: '', handlers: {}, dataset: {}, hidden: true,
            addEventListener(event, handler) { this.handlers[event] = handler; },
            classList: { add() {}, remove() {} }
        });
        const button = element();
        button.dataset.syncMode = options.mode || 'full';
        const pause = element(true), progress = element(), error = element();
        const elements = { syncPause: pause, syncProgress: progress, syncError: error };
        const calls = [], logs = [], delays = [], consoleLogs = [];
        let reloads = 0;
        const state = { run_id: 'a'.repeat(32), fetched: 500, inserted: 500, updated: 0, deleted: 0 };
        const documentMock = {
            querySelectorAll: () => [button],
            getElementById: id => elements[id]
        };
        const fetchMock = async (url, request) => {
            assert(request.body.get('csrf_token') === 'test-csrf', 'CSRF missing');
            if (url.includes('sync_log')) {
                logs.push(request.body.get('error'));
                return { ok: true };
            }
            calls.push(Object.fromEntries(request.body));
            const step = steps.shift();
            assert(step, 'Unexpected additional import request');
            if (step.throw) throw new SyntaxError(step.throw);
            return {
                ok: !step.status || step.status < 400, status: step.status || 200,
                redirected: !!step.redirected,
                json: async () => {
                    if (step.jsonError) throw new SyntaxError(step.jsonError);
                    return step.data || { ok: true, done: true, state };
                }
            };
        };
        const timers = new Map();
        let timerId = 0;
        const setTimer = (callback, ms) => {
            const id = ++timerId;
            timers.set(id, callback);
            delays.push(ms);
            queueMicrotask(() => {
                if (options.pause) pause.handlers.click();
                else if (timers.has(id)) callback();
            });
            return id;
        };
        new Function('document', 'fetch', 'location', 'console', 'setTimeout', 'clearTimeout', 'confirm', 'crypto', importer)(
            documentMock, fetchMock, { reload() { reloads++; } },
            { error(...args) { consoleLogs.push(args); } }, setTimer, id => timers.delete(id),
            () => true, { getRandomValues(bytes) { bytes.fill(1); return bytes; } }
        );
        await button.handlers.click();
        assert(!button.disabled && pause.disabled, 'Controls not restored');
        if (options.fatal) {
            assert(calls.length === 1 && !reloads && !delays.length, 'Fatal error retried');
            assert(error.textContent.includes('Import angehalten'), 'Fatal error not visible');
        } else if (options.pause) {
            assert(calls.length === 1 && !reloads, 'Pause did not stop retry');
            assert(progress.textContent.includes('Pausiert'), 'Paused state not visible');
        } else {
            assert(reloads === 1 && steps.length === 0, 'Import did not finish');
        }
        assert(logs.length === consoleLogs.length, 'Browser errors not sent to server log');
        results.push(name + ': OK');
        return { calls, logs, delays, error };
    }
    const pattern = 'The string did not match the expected pattern.';
    let r = await scenario('Pattern error continues', [{ jsonError: pattern }, {}]);
    assert(r.calls.length === 2 && r.logs[0] === pattern && r.delays[0] === 2000, 'Pattern recovery mismatch');
    r = await scenario('Committed page keeps run identity', [
        { data: { ok: true, done: false, state: { run_id: 'b'.repeat(32), fetched: 500 } } },
        { status: 503, data: { ok: false, error: 'BC timeout' } }, {}
    ]);
    assert(r.calls[1].run_id === 'b'.repeat(32) && r.calls[2].run_id === r.calls[1].run_id, 'Run identity lost');
    r = await scenario('Backoff is capped', [...Array.from({ length: 6 }, () => ({ throw: 'Network failure' })), {}]);
    assert(r.delays.join(',') === '2000,4000,8000,16000,30000,30000', 'Incorrect retry delays');
    r = await scenario('Restart identity survives lost response', [{ throw: 'Lost response' }, {}], { mode: 'restart_full' });
    assert(r.calls[0].run_id.length === 32 && r.calls[0].run_id === r.calls[1].run_id, 'Restart identity changed');
    await scenario('Pause during retry delay', [{ throw: 'Network failure' }], { pause: true });
    await scenario('Expired CSRF stops', [{ status: 403, data: { ok: false, error: 'CSRF' } }], { fatal: true });
    await scenario('Login redirect stops', [{ redirected: true }], { fatal: true });
    await scenario('Rate limit retries', [{ status: 429, data: { ok: false, error: 'Rate limit' } }, {}]);
    document.getElementById('results').textContent = results.join('\n');
    document.title = results.length + ' importer browser tests passed';
})().catch(error => {
    document.getElementById('results').textContent = error.stack;
    document.title = 'FAILED: importer browser tests';
});
</script>
