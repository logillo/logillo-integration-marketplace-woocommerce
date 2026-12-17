import { defineConfig, devices } from '@playwright/test';

// One shop, used in order: the tests build on each other (connect, then
// check out, then book), so they run one at a time.
export default defineConfig({
  // E2E_SUITE=dev: the suite against Logillo's development API (tests-dev/).
  testDir: process.env.E2E_SUITE === 'dev' ? './tests-dev' : './tests',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  // Logillo's development API prices and syncs slower than the stand-in.
  timeout: process.env.E2E_SUITE === 'dev' ? 300_000 : 90_000,
  expect: { timeout: 15_000 },
  // The dev suite types a real API key: no trace or HTML report keeps it.
  reporter: process.env.CI && process.env.E2E_SUITE !== 'dev' ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: `http://localhost:${process.env.E2E_PORT || 8091}`,
    trace: process.env.E2E_SUITE === 'dev' ? 'off' : 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
