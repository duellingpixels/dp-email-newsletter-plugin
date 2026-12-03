import { defineConfig } from '@playwright/test';

export default defineConfig({
      testDir: './tests/e2e',
      timeout: 60_000,
      fullyParallel: true,
      use: {
            baseURL: process.env.E2E_BASE_URL || 'http://localhost:8080',
            trace: 'retain-on-failure',
            video: 'retain-on-failure'
      },
      reporter: [['list'], ['html', { outputFolder: 'playwright-report' }]],
});







