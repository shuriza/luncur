import { defineConfig } from '@playwright/test';

/**
 * Browser tests.
 *
 * These cover what HTTP tests cannot: the served-content sandbox is enforced by
 * the browser, so proving it isolates a visitor from the application's cookies
 * and storage requires a real browser. The suite drives a dedicated server
 * (tests/browser/server.mjs) against its own database, so it never touches the
 * development data.
 */
export default defineConfig({
    testDir: './tests/browser',
    // Only specs are tests; `fixtures.ts` is a helper the specs import.
    testMatch: '**/*.spec.ts',
    fullyParallel: false,
    workers: 1,
    reporter: [['list']],
    use: {
        baseURL: `http://127.0.0.1:${process.env.BROWSER_PORT ?? '8001'}`,
        trace: 'retain-on-failure',
    },
    webServer: {
        command: 'node tests/browser/server.mjs',
        url: `http://127.0.0.1:${process.env.BROWSER_PORT ?? '8001'}/healthz`,
        reuseExistingServer: !process.env.CI,
        timeout: 120_000,
    },
});
