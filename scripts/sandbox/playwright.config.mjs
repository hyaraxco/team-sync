import { createRequire } from 'node:module';
import { sandboxE2ETarget } from '../../team-sync-fe/e2e/target.mjs';

const require = createRequire('/opt/fe/package.json');
const { defineConfig, chromium } = require('@playwright/test');
const executablePath = chromium.executablePath();
if (!executablePath.startsWith('/opt/browsers/')) {
  throw new Error('Sandbox browser must come from /opt/browsers.');
}

const { apiBaseUrl, frontendBaseUrl } = sandboxE2ETarget();
const api = new URL(apiBaseUrl);
const frontend = new URL(frontendBaseUrl);
process.env.E2E_LANE = 'sandbox';

export default defineConfig({
  testDir: '/source/team-sync-fe/e2e',
  globalSetup: '/source/team-sync-fe/e2e/global-setup.ts',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  outputDir: '/scratch/results/roles/test-results',
  reporter: [
    ['list'],
    ['junit', { outputFile: '/scratch/reports/roles-junit.xml' }],
  ],
  use: {
    baseURL: frontendBaseUrl,
    browserName: 'chromium',
    headless: true,
    launchOptions: { executablePath },
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'off',
    actionTimeout: 15_000,
    navigationTimeout: 30_000,
  },
  webServer: [
    {
      command: `php artisan serve --host=${api.hostname} --port=${api.port} --no-reload`,
      cwd: '/source/team-sync-be',
      url: new URL('/up', api).href,
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: `node /opt/fe/node_modules/vite/bin/vite.js --host ${frontend.hostname} --port ${frontend.port} --strictPort`,
      cwd: '/source/team-sync-fe',
      env: { VITE_API_BASE_URL: apiBaseUrl },
      url: frontendBaseUrl,
      reuseExistingServer: false,
      timeout: 60_000,
    },
  ],
});
