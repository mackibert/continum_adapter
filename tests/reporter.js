// @ts-check
/**
 * Custom Playwright Reporter für Herzstiftung Smoke-Tests.
 *
 * Immer: schreibt Ergebnisse nach test-results/smoke-latest.json
 * Optional: POSTet an SMOKE_REPORT_URL (für Remote-Schedule → Admin-Backend)
 */
const fs    = require('fs');
const path  = require('path');
const https = require('https');
const http  = require('http');
const { URL } = require('url');

class SmokeReporter {
  constructor(options = {}) {
    this._results    = [];
    this._startTime  = 0;
    this._outputFile = options.outputFile || null;
  }

  onBegin() {
    this._startTime = Date.now();
  }

  onTestEnd(test, result) {
    const error = result.status !== 'passed'
      ? (result.error?.message ?? 'Unbekannter Fehler')
          .replace(/\x1B\[[0-?]*[ -/]*[@-~]/g, '')
          .split('\n')
          .map(line => line.trim())
          .filter(Boolean)
          .slice(0, 6)
          .join(' | ')
      : null;
    this._results.push({
      name:        test.title,
      status:      result.status === 'passed' ? 'pass' : 'fail',
      duration_ms: result.duration,
      error,
    });
  }

  async onEnd() {
    const passed  = this._results.filter(r => r.status === 'pass').length;
    const failed  = this._results.length - passed;
    const payload = {
      run_at:       new Date().toISOString(),
      triggered_by: process.env.SMOKE_TRIGGERED_BY || 'schedule',
      total_tests:  this._results.length,
      passed,
      failed,
      duration_ms:  Date.now() - this._startTime,
      results:      this._results,
    };

    // 1) Immer lokal speichern
    // Priorität: Constructor-Option > RESULTS_FILE env var > Standard-Pfad
    const outFile = this._outputFile
      ? path.resolve(__dirname, this._outputFile)
      : process.env.RESULTS_FILE
        ? path.resolve(__dirname, '..', process.env.RESULTS_FILE)
        : path.resolve(__dirname, '../test-results/smoke-latest.json');
    const outDir = path.dirname(outFile);
    if (!fs.existsSync(outDir)) fs.mkdirSync(outDir, { recursive: true });
    fs.writeFileSync(outFile, JSON.stringify(payload, null, 2));

    // 2) Optional: an Admin-Backend POSTen
    const baseUrl = process.env.SMOKE_REPORT_URL;
    const apiKey  = process.env.API_KEY;
    if (!baseUrl || !apiKey) return;

    const body = JSON.stringify(payload);
    const url  = new URL('/index.php?action=smoke_save', baseUrl);
    const lib  = url.protocol === 'https:' ? https : http;

    await new Promise(resolve => {
      const req = lib.request({
        hostname: url.hostname,
        port:     url.port || undefined,
        path:     url.pathname + url.search,
        method:   'POST',
        headers:  {
          'Content-Type':   'application/json',
          'X-Api-Key':      apiKey,
          'Content-Length': Buffer.byteLength(body),
        },
      }, res => {
        res.resume();
        res.on('end', () => {
          console.log(`[smoke-reporter] Ergebnisse gespeichert (HTTP ${res.statusCode})`);
          resolve(undefined);
        });
      });
      req.on('error', e => {
        console.warn('[smoke-reporter] Fehler beim Speichern:', e.message);
        resolve(undefined);
      });
      req.write(body);
      req.end();
    });
  }
}

module.exports = SmokeReporter;
