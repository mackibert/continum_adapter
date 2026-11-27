// @ts-check
const { defineConfig, devices } = require('@playwright/test');
require('dotenv').config();

module.exports = defineConfig({
  testDir:       './tests',
  testMatch:     '**/bestellungen_order_flow.spec.js',
  fullyParallel: false,
  retries:       0,
  workers:       1,
  timeout:       120000,
  reporter:      [['line'], ['./tests/reporter.js', { outputFile: '../test-results/bestellungen-flow-latest.json' }]],
  use: {
    // baseURL gilt nur für relative page.goto()-Aufrufe.
    // herzstiftung.de wird mit absoluten URLs angesteuert.
    baseURL:           process.env.TEST_BASE_URL || 'http://localhost:8090',
    trace:             'retain-on-failure',
    screenshot:        'only-on-failure',
    video:             'retain-on-failure',
    actionTimeout:     15000,
    navigationTimeout: 30000,
  },
  // webServer nur starten wenn kein TEST_BASE_URL gesetzt (d.h. lokaler Betrieb)
  ...(process.env.TEST_BASE_URL ? {} : {
    webServer: {
      command: 'export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH" && php -S localhost:8090',
      url:     'http://localhost:8090',
      reuseExistingServer: true,
      cwd:     process.cwd(),
    },
  }),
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
