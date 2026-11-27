// @ts-check
const { defineConfig, devices } = require('@playwright/test');
require('dotenv').config();

/**
 * Tiefer E2E-Test der Online-Sprechstunde (herzstiftung.de).
 * Läuft seriell, ein Worker, mit Screenshots/Video/Trace für die Doku.
 */
module.exports = defineConfig({
  testDir:       './tests',
  testMatch:     '**/herzstiftung_sprechstunde.spec.js',
  fullyParallel: false,
  retries:       1,
  workers:       1,
  timeout:       120000,
  reporter:      [['line'], ['./tests/reporter.js', { outputFile: '../test-results/sprechstunde-latest.json' }]],
  use: {
    baseURL:           'https://herzstiftung.de',
    trace:             'retain-on-failure',
    screenshot:        'only-on-failure',
    video:             'retain-on-failure',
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
