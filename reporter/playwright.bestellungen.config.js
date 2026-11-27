// @ts-check
const { defineConfig, devices } = require('@playwright/test');
require('dotenv').config();

module.exports = defineConfig({
  testDir:       './tests',
  testMatch:     '**/bestellungen_e2e.spec.js',
  fullyParallel: false,
  retries:       0,
  workers:       1,
  reporter:      [['line'], ['./tests/reporter.js', { outputFile: '../test-results/bestellungen-e2e-latest.json' }]],
  use: {
    baseURL:           process.env.TEST_BASE_URL || 'http://localhost:8080',
    trace:             'retain-on-failure',
    screenshot:        'only-on-failure',
    actionTimeout:     10000,
    navigationTimeout: 15000,
  },
  webServer: {
    command: 'export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH" && php -S localhost:8080',
    url:     'http://localhost:8080',
    reuseExistingServer: true,
    cwd:     process.cwd(),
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
