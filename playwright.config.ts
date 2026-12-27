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
    // The single-process PHP server handles redirects and nested CSS requests
    // in sequence. A cold local run can exceed Playwright's default 5 seconds.
    timeout: 90_000,
    expect: { timeout: 15_000 },
    reporter: [['list']],
    use: {
        baseURL: `http://127.0.0.1:${process.env.BROWSER_PORT ?? '8001'}`,
        trace: 'retain-on-failure',
    },
    webServer: {
        command: 'node tests/browser/server.mjs',
        url: `http://127.0.0.1:${process.env.BROWSER_PORT ?? '8001'}/healthz`,
        // A stale process can have a different APP_URL, database, or asset
        // build and makes local failures look like missing form controls.
        // Reuse is opt-in for deliberate debugging only.
        reuseExistingServer: process.env.PLAYWRIGHT_REUSE_SERVER === 'true',
        timeout: 180_000,
    },
});
