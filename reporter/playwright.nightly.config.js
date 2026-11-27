// @ts-check
/**
 * Nächtliche Routine (Remote-Schedule / Anthropic CCR).
 *
 * Bündelt die schnellen Smoke-Tests UND den tiefen Sprechstunde-Test.
 * Der finale Versand des Sprechstunden-Formulars wird hier BEWUSST
 * unterdrückt (SPRECH_SUBMIT=0), damit nachts keine echten Anfragen
 * entstehen. Übersteuerbar durch explizites Setzen von SPRECH_SUBMIT=1.
 *
 * Der Reporter schreibt wie gewohnt test-results/smoke-latest.json und
 * POSTet optional an SMOKE_REPORT_URL → Ergebnis erscheint in der
 * Smoke-Anzeige des Admin-Backends.
 */

// Kein echter Formularversand im Nightly (nur wenn nicht ausdrücklich anders gesetzt).
process.env.SPRECH_SUBMIT = process.env.SPRECH_SUBMIT || '0';

const { defineConfig, devices } = require('@playwright/test');
require('dotenv').config();

module.exports = defineConfig({
  testDir:       './tests',
  testMatch:     ['**/herzstiftung_smoke.spec.js', '**/herzstiftung_sprechstunde.spec.js'],
  fullyParallel: false,
  retries:       1,
  workers:       1,
  timeout:       120000,
  reporter:      [['line'], ['./tests/reporter.js']],
  use: {
    baseURL:           'https://herzstiftung.de',
    trace:             'off',
    screenshot:        'only-on-failure',
    actionTimeout:     20000,
    navigationTimeout: 30000,
  },
  projects: [
    {
      name: 'chromium',
      use: {
        ...devices['Desktop Chrome'],
        launchOptions: {
          args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage', '--disable-gpu'],
        },
      },
    },
  ],
});
