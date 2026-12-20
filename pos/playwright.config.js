import { defineConfig } from '@playwright/test';
import { BASE_URL, LOCAL, LOCAL_ENV } from './tests/e2e/env.js';

// Task 31: the till offline, in Chromium at 360 × 740. One PHP server and one database, so tests run one at a time.
export default defineConfig({
    testDir: 'tests/e2e',
    globalSetup: './tests/e2e/global-setup.js',
    workers: 1,
    timeout: 60_000,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        browserName: 'chromium',
        baseURL: BASE_URL,
        viewport: { width: 360, height: 740 },
        ignoreHTTPSErrors: true,
        serviceWorkers: 'allow',
        trace: 'retain-on-failure',
        // D15 test: a plain-HTTP address that is not localhost, so the browser treats the page as insecure.
        launchOptions: { args: ['--host-resolver-rules=MAP takar.test 127.0.0.1'] },
    },
    webServer: LOCAL ? {
        command: 'php artisan serve --host=127.0.0.1 --port=8001 --no-reload', // --no-reload passes LOCAL_ENV through
        url: 'http://127.0.0.1:8001/up',
        env: LOCAL_ENV,
        reuseExistingServer: false,
        timeout: 60_000,
    } : undefined,
});
