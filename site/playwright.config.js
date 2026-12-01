// @ts-check
const { defineConfig, devices } = require('@playwright/test');
const os = require('os');
const path = require('path');

const PORT = 8090;
const dir = process.env.COSMO_E2E_DIR || path.join(os.tmpdir(), 'cc-e2e-' + process.pid);
process.env.COSMO_E2E_DIR = dir;

module.exports = defineConfig({
  testDir: 'tests/e2e',
  outputDir: 'tests/e2e/artifacts/results',
  fullyParallel: false,
  workers: 1,
  timeout: 60000,
  reporter: [['list']],
  use: {
    baseURL: `http://127.0.0.1:${PORT}`,
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: {
    command: `rm -rf ${dir} && mkdir -p ${dir} && PHP_CLI_SERVER_WORKERS=4 COSMO_CONFIG=tests/e2e/config.e2e.php COSMO_E2E_DIR=${dir} php -S 127.0.0.1:${PORT} -t public tests/e2e/router.php`,
    url: `http://127.0.0.1:${PORT}/help`,
    reuseExistingServer: false,
    timeout: 30000,
  },
});
