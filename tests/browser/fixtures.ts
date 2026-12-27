import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * The fixture the seeder published, read once per run.
 *
 * The project is addressed by its ULID, which no run can predict, so the seeder
 * writes it out (see `BrowserFixturesSeeder`) rather than any spec hard-coding
 * a value that would not survive the next `migrate`.
 */

/**
 * The port the suite's own server answers on.
 *
 * Defined once because three places need the same number: the Playwright base
 * URL, the readiness probe, and the cookie origin. When they disagree the server
 * listens on one port while the tests drive another, which fails as an
 * unhelpful timeout rather than as a mismatch.
 */
export const BROWSER_PORT = process.env.BROWSER_PORT ?? '8001';

const fixture = JSON.parse(
    readFileSync(
        resolve(
            process.cwd(),
            'storage/framework/testing/browser/framework/browser-fixtures.json',
        ),
        'utf8',
    ),
) as {
    email: string;
    password: string;
    slug: string;
    projectId: string;
    customHost: string;
};

export const browserFixture = fixture;

/**
 * The absolute origin the test server answers on, which `addCookies` needs and
 * which cannot be hard-coded because the port is chosen per run.
 */
export function browserOrigin(): string {
    return `http://127.0.0.1:${BROWSER_PORT}`;
}

/**
 * Signs in as the fixture account and waits for the dashboard, so a spec starts
 * from a session a real form produced rather than an injected cookie.
 */
export async function signIn(page: Page): Promise<void> {
    await page.goto('/login');
    await page.locator('input[name="email"]').fill(fixture.email);
    await page.locator('input[name="password"]').fill(fixture.password);
    await page.locator('[data-test="login-button"]').click();
    await expect(page).toHaveURL(/\/dashboard/);
}
