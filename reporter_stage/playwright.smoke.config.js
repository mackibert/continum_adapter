// @ts-check
const { defineConfig, devices } = require('@playwright/test');
require('dotenv').config();

module.exports = defineConfig({
  testDir:       './tests',
  testMatch:     '**/herzstiftung_smoke.spec.js',
  fullyParallel: false,
  retries:       1,
  workers:       1,
  reporter:      [['line'], ['./tests/reporter.js']],
  use: {
    baseURL:             'https://herzstiftung.de',
    trace:               'off',
    screenshot:          'only-on-failure',
    actionTimeout:       15000,
    navigationTimeout:   20000,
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
